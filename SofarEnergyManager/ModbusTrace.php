<?php

/** Only a timeout before the very first reply byte qualifies for verification. */
final class SofarEmptyReplyTimeout extends RuntimeException {}
final class SofarForeignTransaction extends RuntimeException {}

/** Per action, record only frame metadata and verified control-register differences. */
trait SofarModbusTrace
{
    private string $stage = 'Vorprüfung';
    private array $events = [];
    private int $attempts = 0;
    private int $acks = 0;
    private int $verified = 0;
    private int $reads = 0;

    private string $mismatch = '';

    // Only configuration words from snapshot(). Never serialize the identity or its hash.
    private const BLOCKS = [
        'meter'  => [0x1060,'PCC-Messung'],
        'pcc'    => [0x106A,'Netzbezugsgrenze'],
        'mode'   => [0x1110,'Betriebsart'],
        'timing' => [0x1111,'Zeitplan'],
        'tou'    => [0x1120,'Tarifregel'],
        'peak'   => [0x1130,'Spitzenkappung'],
        'bat'    => [0x1044,'Batterie']
    ];

    public function registerMismatch(): string
    {
        return $this->mismatch;
    }

    /** Describe the values already in memory, without a second read or a new decision. */
    private function failComparison(string $reason, array $before, array $expected, array $actual): void
    {
        $diff=[];
        $matched=[];
        if (isset($expected['device']) && $expected['device']!==$actual['device']) {
            $diff[]='Gerätekennung abweichend · Identitätsdaten ausgeblendet';
        } else {
            foreach (self::BLOCKS as $key=>[$base,$label]) {
                if (!isset($expected[$key])) continue;
                $old=(array)$before[$key];
                $read=(array)$actual[$key];
                foreach ((array)$expected[$key] as $i=>$target) {
                    if ($read[$i]===$target && $old[$i]===$target) continue;
                    $addr=$base+$i;
                    $line=sprintf('0x%04X (%d) · %s · vorher %d · Soll %d · Ist %d',
                        $addr,$addr,$label,$old[$i],$target,$read[$i]);
                    if ($read[$i]!==$target) $diff[]=$line;
                    else $matched[]=$line;
                }
            }
        }
        if (!$diff) $diff[]='Vergleich abweichend · kein einzelnes Register zuordenbar';
        $this->mismatch=$this->stage.' · '.$reason."\n".implode("\n",$diff);
        if ($matched) $this->mismatch.="\nWie angefordert geändert\n".implode("\n",$matched);
        $more=count($diff)>1 ? ' · weitere Abweichungen '.(count($diff)-1) : '';
        throw new RuntimeException($reason.' · '.$diff[0].$more);
    }

    private function requireSnapshot(array $before, array $expected, array $actual, string $reason): void
    {
        if ($actual!==$expected) $this->failComparison($reason,$before,$expected,$actual);
    }

    public function stage(string $name): void
    {
        $this->stage = $name;
    }

    public function attemptedWrite(): bool
    {
        return $this->attempts > 0;
    }

    public function report(): string
    {
        $summary = 'FC03 gelesen '.$this->reads.' · ';
        if (!$this->attempts) $summary .= 'kein FC16 versucht';
        else {
            $summary .= sprintf('FC16 versucht %d, quittiert %d, rückgelesen %d',
                $this->attempts,$this->acks,$this->verified);
            if ($this->verified < $this->attempts) $summary .= ' · Wirkung prüfen, nicht erneut senden';
        }
        return $summary.($this->events ? ' | '.implode(' | ',$this->events) : '');
    }

    private static function readFailure(array $meta): string
    {
        if ($meta['timed_out']??false) return 'Zeitüberschreitung';
        return ($meta['eof']??false) ? 'Verbindung beendet' : 'Lesefehler';
    }

    private function receive(int $size, string $part): string
    {
        $s='';
        while (strlen($s)<$size) {
            $b=@fread($this->sock,$size-strlen($s));
            if (!is_string($b) || $b==='') {
                $meta=stream_get_meta_data($this->sock);
                $message=sprintf('%s · %s %d/%d Byte',self::readFailure($meta),$part,strlen($s),$size);
                if (($meta['timed_out']??false) && $part==='MBAP-Kopf' && $s==='') {
                    throw new SofarEmptyReplyTimeout($message);
                }
                throw new RuntimeException($message);
            }
            $s.=$b;
        }
        return $s;
    }

    private static function exceptionText(int $code): string
    {
        $text=[1=>'Funktion unzulässig',2=>'Registeradresse unzulässig',3=>'Datenwert unzulässig',
            4=>'Gerätefehler',5=>'Bearbeitung läuft',6=>'Gerät beschäftigt',8=>'Speicherparitätsfehler',
            10=>'Gateway-Pfad nicht verfügbar',11=>'Zielgerät antwortet dem Gateway nicht'];
        return sprintf('Modbus-Ausnahme 0x%02X · %s',$code,$text[$code]??'unbekannter Code');
    }

    private function exchange(string $pdu): string
    {
        ['fc'=>$fc,'a'=>$a,'n'=>$n]=unpack('Cfc/na/nn',$pdu);
        $raw=pack('nnnC',++$this->tx,0,strlen($pdu)+1,$this->unit).$pdu;
        $frame=sprintf('%s · TID %d FC%02d (0x%02X) 0x%04X × %d',
            $this->stage,$this->tx,$fc,$fc,$a,$n);
        $start=microtime(true);
        $elapsed=static fn()=>sprintf('%.0f ms',(microtime(true)-$start)*1000);
        if ($fc===16) $this->attempts++;
        try {
            $sent=@fwrite($this->sock,$raw);
            $this->check($sent===strlen($raw),'Senden unvollständig · '.(int)$sent.'/'.strlen($raw).' Byte');
            $frame.=' · gesendet '.$sent.' Byte';
            $h=unpack('ntx/nprotocol/nlength/Cunit',$this->receive(7,'MBAP-Kopf'));
            $this->check($h['protocol']===0,'Protokoll-ID ungleich 0');
            $this->check($h['unit']===$this->unit,'Geräteadresse abweichend');
            $this->check($h['length']>=3 && $h['length']<=254,'Ungültige MBAP-Länge '.$h['length']);
            if ($h['tx']!==$this->tx) {
                throw new SofarForeignTransaction('Fremde Transaktions-ID '.$h['tx'].' · erwartet '.$this->tx);
            }
            $resp=$this->receive($h['length']-1,'Antwortdaten');
            if (ord($resp[0])===($fc|128)) {
                $this->check(strlen($resp)===2,'Fehlerantwort mit falscher Länge');
                throw new RuntimeException(self::exceptionText(ord($resp[1])));
            }
            $this->check(ord($resp[0])===$fc,sprintf('Falscher Funktionscode 0x%02X',ord($resp[0])));
            if ($fc===16) {
                $this->check(strlen($resp)===5,'Schreibantwort '.strlen($resp).'/5 Byte');
                $echo=unpack('na/nn',substr($resp,1));
                $this->check($resp===substr($pdu,0,5),
                    sprintf('Falsche Quittung 0x%04X × %d',$echo['a'],$echo['n']));
                $this->acks++;
                $this->events[]=$frame.' · quittiert in '.$elapsed();
            } else {
                $this->check(ord($resp[1])===2*$n && strlen($resp)===2+2*$n,
                    sprintf('Lesedaten %d/%d Byte, angekündigt %d',strlen($resp)-2,2*$n,ord($resp[1])));
                $this->reads++;
                if ($this->attempts===0 && $this->reads===1) $this->events[]=$frame.' · OK in '.$elapsed();
            }
            return $resp;
        } catch (RuntimeException $e) {
            $message=$frame.' · '.$e->getMessage().' · '.$elapsed();
            if ($e instanceof SofarForeignTransaction) {
                throw new SofarForeignTransaction($message,0,$e);
            }
            if ($fc===16 && $e instanceof SofarEmptyReplyTimeout) {
                throw new SofarEmptyReplyTimeout($message,0,$e);
            }
            throw new RuntimeException($message,0,$e);
        }
    }

    private function readRaw(int $address, int $count): array
    {
        $r=$this->exchange(pack('Cnn',3,$address,$count));
        return array_values(unpack('n*',substr($r,2)));
    }
}

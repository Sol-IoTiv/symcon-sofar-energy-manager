<?php

require_once __DIR__.'/GridCharge.php';
require_once __DIR__.'/Tariff.php';
require_once __DIR__.'/PccLimit.php';
require_once __DIR__.'/Season.php';
require_once __DIR__.'/ModbusTrace.php';

/** Modbus TCP for the checked HYD SP2 generation. No arbitrary write API. */
final class SofarDevice
{
    use SofarGridCharge, SofarModbusTrace, SofarTariff, SofarPccLimit, SofarSeason;

    private string $host;
    private int $port;
    private int $unit = 1;
    const MODES = [0=>'Eigenverbrauch',1=>'Tarifzeit',2=>'Zeitplan',3=>'Passiv',4=>'Spitzenkappung',5=>'Insel',6=>'Generator'];
    private $sock;
    private int $tx = 0;
    function check(bool $ok, string $msg): void {
        if (!$ok) throw new RuntimeException($msg);
    }
    function connect(string $host, int $port, int $unit): void {
        $this->check((bool)filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4), 'Gateway-Adresse ungültig');
        $this->check($port >= 1 && $port <= 65535 && $unit >= 1 && $unit <= 247, 'Port oder Unit ungültig');
        $this->host = $host;
        $this->port = $port;
        $this->unit = $unit;
        $start=microtime(true);
        $this->sock = @stream_socket_client("tcp://".$host.":".$port, $eno, $error, 3);
        $this->check(is_resource($this->sock), sprintf('TCP-Verbindung fehlgeschlagen · Fehler %d · %.0f ms',$eno,(microtime(true)-$start)*1000));
        stream_set_timeout($this->sock, 3);
    }
    function close(): void {
        if (is_resource($this->sock)) fclose($this->sock);
    }
    private bool $tidRecovered=false;
    private ?array $lastSnapshot=null;

    // Never combine parts of a snapshot from different TCP connections.
    public function snapshot(): array
    {
        try {
            $data=$this->snapshotRaw();
        } catch (SofarForeignTransaction $e) {
            $this->reconnectForVerification($e);
            $data=$this->snapshotRaw();
            $this->check($this->lastSnapshot===null || $this->lastSnapshot['device']===$data['device'],
                'Gerät nach Neuverbindung gewechselt');
        }
        return $this->lastSnapshot=$data;
    }

    public function read(int $address, int $count): array
    {
        try {
            return $this->readRaw($address,$count);
        } catch (SofarForeignTransaction $e) {
            $this->reconnectForVerification($e);
            $live=$this->snapshotRaw();
            if ($this->lastSnapshot!==null) {
                $this->requireSnapshot($this->lastSnapshot,$this->lastSnapshot,$live,
                    'Gerät oder Einstellungen nach Neuverbindung geändert');
            }
            $this->lastSnapshot=$live;
            return $this->readRaw($address,$count);
        }
    }

    private function snapshotRaw(): array {
        $identity=pack('n*',...$this->readRaw(0x445,22));
        $this->check(substr($identity,0,3)==='SP2' && strlen(trim(substr($identity,0,16),"\x00 "))===14 &&
            substr($identity,16)==='V0010V1212020V1212020V121202' && $this->readRaw(0x44,1)[0]===0x0124,
            'Anderes Gerät oder andere Firmware. Neu prüfen.');
        $mode=$this->readRaw(0x1110,36);
        return ['device'=>hash('sha256',$identity),'mode'=>$mode[0],
            'timing'=>array_slice($mode,1,15),'tou'=>array_slice($mode,16,16),
            'peak'=>array_slice($mode,32,4),'bat'=>$this->readRaw(0x1044,19)];
    }
    function clock(int $w): string {
        $this->check(($w>>8)<24 && ($w&255)<60,'Ungültige Uhrzeit');
        return sprintf('%02d:%02d',$w>>8,$w&255);
    }
    function watts(array $r,int $i): int {return $r[$i]*65536+$r[$i+1];}
    function info(array $d): string {
        $b=$d['bat']; $t=$d['tou']; $s=$d['timing'];
        return (self::MODES[$d['mode']]??'Modus '.$d['mode']).' · DOD '.$b[9].'% / EOD '.$b[10].'%'.
            ' · Tarif #'.$t[0].($t[1]?' an ':' aus ').$this->clock($t[2]).'–'.$this->clock($t[3]).' · '.$t[4].'% · '.$this->watts($t,5).' W'.
            ' · Zeitplan #'.$s[0].' Laden '.(($s[1]&1)?'an ':'aus ').$this->clock($s[2]).'–'.$this->clock($s[3]).' · '.$this->watts($s,6).' W'.
            ' · Entladen '.(($s[1]&2)?'an ':'aus ').$this->clock($s[4]).'–'.$this->clock($s[5]).' · '.$this->watts($s,8).' W';
    }

    private static function signed(int $word): int
    {
        return $word >= 32768 ? $word - 65536 : $word;
    }

    /** Only used for values without an existing Symcon data source. */
    function measurements(array $missing): array
    {
        $out = [];
        $groups = [
            0x0404 => [1, ['State' => [0,1]]],
            0x0488 => [1, ['Grid' => [0,100,'signed']]],
            0x04af => [1, ['House' => [0,100]]],
            0x05c4 => [1, ['PV' => [0,10]]],
            0x0604 => [7, ['Voltage'=>[0,10], 'Current'=>[1,100,'signed'],
                'Battery'=>[2,100,'signed'], 'Temperature'=>[3,1,'signed'],
                'SOC'=>[4,1], 'SOH'=>[5,1], 'Cycles'=>[6,1]]],
            0x0684 => [14, ['PVToday'=>[0,100,'pair'], 'HouseToday'=>[4,100,'pair'],
                'ImportToday'=>[8,100,'pair'], 'ExportToday'=>[12,100,'pair']]]
        ];
        foreach ($groups as $start => [$count,$fields]) {
            $wanted = array_intersect_key($fields, array_flip($missing));
            if (!$wanted) continue;
            $words = $this->read($start, $count);
            foreach ($wanted as $key => $field) {
                [$offset,$scale] = $field;
                $value = $words[$offset];
                if (($field[2] ?? '') === 'signed') $value = self::signed($value);
                if (($field[2] ?? '') === 'pair') $value = $this->watts($words, $offset);
                $out[$key] = $scale === 1 ? $value : $value / $scale;
            }
        }
        return $out;
    }

    function plan(array $d, array $input): array
    {
        $this->check(count($input) === 3 && array_keys($input) === [0,1,2], 'Eingaben prüfen');
        foreach ($input as $v) $this->check(is_int($v),'Nur ganze Zahlen zulässig');
        [$task,$mode,$target] = $input;
        $old = $d['mode'];
        $t = $d['tou'];
        $s = $d['timing'];
        $allowed = [0,1,2,4];
        $this->check(in_array($old,$allowed,true), 'Sondermodus am Gerät prüfen');
        $this->check($t[15] === 0 && $s[14] === 0 && $d['bat'][15] === 0, 'Konfiguration beschäftigt oder fehlerhaft');
        if ($task === 1) {
            $this->check(in_array($mode,$allowed,true),'Modus gesperrt');
            $this->check($old !== $mode,'Keine Änderung');
            $address = 0x1110;
            $words = $expected = [$mode];
            $label = self::MODES[$old].' → '.self::MODES[$mode];
            if ($mode === 1) {
                $this->check($t[0]===0 && $t[1]===1 && $t[10]===0 && $t[4]>=30 && $t[4]<=100,
                    'Tarifregel 0 ist nicht als aktive Laderegel bestätigt');
                $label .= ' · '.$this->info($d);
            }
            if ($mode === 2) {
                $this->check($s[0]===0 && $s[1]>=1 && $s[1]<=3, 'Zeitplan 0 ist nicht aktiv');
                $label .= ' · '.$this->info($d);
            }
            if ($mode === 4) {
                $buy = $this->watts($d['peak'],0);
                $sell = $this->watts($d['peak'],2);
                $this->check(min($buy,$sell)>=100 && max($buy,$sell)<=65535, 'Schwellen prüfen');
                $label .= " · Bezug $buy W / Export $sell W";
            }
            if ($mode !== 0) $label .= ' · Auch weitere hinterlegte Regeln können aktiv werden.';
        } elseif ($task === 2) {
            $this->check($old === 0 && $t[0] === 0 && in_array($t[1],[0,1],true)
                && array_slice($t,10) === [0,0,0,0,0,0], 'Nur Tarifregel 0 im Eigenverbrauch ohne Zusatzfunktionen');
            $this->check($target>=30 && $target<=100 && $t[4]>=30 && $t[4]<=100,'Ziel außerhalb von 30 bis 100 %');
            $this->check($target !== $t[4], 'Keine Änderung');
            $this->check($this->clock($t[2]) !== $this->clock($t[3]) && $this->watts($t,5)>0, 'Tarifregel prüfen');
            $address = 0x1120;
            $expected = $t;
            $expected[4] = $target;
            $words = $expected;
            $words[15] = 1;
            $label = 'Tarifziel #0 '.$t[4].'% → '.$target.'% · Regel bleibt '.($t[1]?'an':'aus').
                ' · '.$this->clock($t[2]).'–'.$this->clock($t[3]).' · '.$this->watts($t,5).' W · Modus bleibt Eigenverbrauch';
        } else {
            throw new RuntimeException('Zuerst einen Test wählen');
        }
        return ['address'=>$address,'words'=>$words,'expected'=>$expected,'label'=>$label,
            'hash'=>hash('sha256',serialize([$d,$input,$words]))];
    }

    /** Re-check the whole preview. A timeout never causes a second write. */
    function confirm(array $input, string $hash, int $until): string
    {
        $before = $this->snapshot();
        $plan = $this->plan($before,$input);
        $this->check(hash_equals($plan['hash'],$hash),'Gerät oder Einstellungen geändert. Neue Vorschau nötig.');
        $a = $plan['address'];
        $n = count($plan['words']);
        $this->check(($a === 0x1110 && $n === 1) || ($a === 0x1120 && $n === 16),'Registerblock gesperrt');
        $state = $this->read(0x0404,1)[0];
        $this->check(in_array($state,[0,2],true),'Wechselrichter nicht in Warte- oder Netzbetrieb');
        $this->check($until >= time() && $until <= time()+60,'Vorschau abgelaufen');
        $this->stage('Einzeltest');
        $this->writeChecked($a,$plan['words'],$plan['expected'],$before);
        return 'Rücklesung bestätigt · '.$plan['label'];
    }

    private function reconnectForVerification(RuntimeException $error): void
    {
        if (!isset($this->host,$this->port)) throw $error;
        if ($error instanceof SofarForeignTransaction) {
            if ($this->tidRecovered) throw $error;
            $this->tidRecovered=true;
        }
        $this->events[]=$error->getMessage();
        $this->close();
        $this->connect($this->host,$this->port,$this->unit);
        $this->events[]='Neue TCP-Verbindung · nur FC03 zur Prüfung';
    }

    private const WAIT_SECONDS = 30;
    private const POLL_SECONDS = 2;

    /** Allow only old/new values and a pending commit while the 16 words settle. */
    private function pendingRule(array $actual, array $expected, array $old): string
    {
        if ($actual[15]>1) {
            $this->failComparison($this->stage.' · SOFAR 0x112F meldet Fehler '.$actual[15],
                ['tou'=>$old],['tou'=>$expected],['tou'=>$actual]);
        }
        $diff=[];
        foreach ($expected as $j=>$target) {
            if ($actual[$j]===$target) continue;
            $delta=sprintf('0x%04X Soll %d Ist %d',0x1120+$j,$target,$actual[$j]);
            if ($actual[$j]!==$old[$j] && !($j===15 && $actual[$j]===1)) {
                $this->failComparison($this->stage.' · Rücklesung abweichend · unerwarteter Wert · '.$delta,
                    ['tou'=>$old],['tou'=>$expected],['tou'=>$actual]);
            }
            $diff[]=$delta;
        }
        return implode(', ',array_slice($diff,0,4));
    }

    /** Both observations must come from one connection. Only FC03 is used here. */
    private function readPair(int $address, int $count, bool $fresh): array
    {
        if ($fresh) $block=$this->snapshotRaw();
        $values=$this->readRaw($address,$count);
        if (!$fresh) {
            $this->stage($this->stage.' · Nachprüfung');
            $block=$this->snapshotRaw();
        }
        return [$count===1 ? $values[0] : $values,$block];
    }

    /** Verification is read-only. Each write gets its own monotonic deadline. */
    private function waitForChange(int $address, array $expected, array $before, bool $silent, float $start): void
    {
        $rule=$address===0x1120;
        $select=$rule && count($expected)===1;
        $length=$rule ? 16 : 1;
        $candidate=null;
        $key=$rule ? 'tou' : 'mode';
        $target=$rule ? $expected : $expected[0];
        $planned=array_replace($before,[$key=>$target]);
        $step=$this->stage;
        $deadline=$start+self::WAIT_SECONDS;
        $checks=0;
        $next=hrtime(true)/1e9;
        $conflicts=0;
        do {
            $remaining=$next-hrtime(true)/1e9;
            if ($remaining>0) usleep((int)ceil($remaining*1e6));
            $this->stage($step.($rule ? ' · Regelprüfung ' : ' · Modusprüfung ').(++$checks));
            $fresh=$silent && $checks===1;
            try {
                [$direct,$snapshot]=$this->readPair($address,$length,$fresh);
            } catch (SofarForeignTransaction $e) {
                // Restart the entire pair, never the write or the deadline.
                if (hrtime(true)/1e9 >= $deadline) throw $e;
                $this->reconnectForVerification($e);
                $this->check(hrtime(true)/1e9 < $deadline,'Prüffrist bei Neuverbindung abgelaufen');
                $fresh=true;
                [$direct,$snapshot]=$this->readPair($address,$length,true);
            }
            if ($snapshot['device']!==$before['device']) {
                $this->failComparison($fresh ? 'Gerät nach Neuverbindung gewechselt' : 'Gerätekennung abweichend',
                    $before,$planned,$snapshot);
            }
            if (array_replace($snapshot,[$key=>$before[$key]])!==$before) {
                $this->failComparison($fresh ? 'Weitere Einstellungen nach Neuverbindung geändert' :
                    $step.' · Gerätekennung, Modus oder Konfiguration abweichend',$before,$planned,$snapshot);
            }
            $block=$snapshot[$key];
            // A slot selection has no known payload. Require two stable, complete pairs.
            if ($select) {
                foreach ([$direct,$block] as $t) {
                    $this->check(in_array($t[0],[$before['tou'][0],$expected[0]],true)
                        && in_array($t[15],[0,1],true),'Unerwartete Tarifauswahl oder Übernahme');
                }
                $stable=$direct===$block && $block[0]===$expected[0] && $block[15]===0;
                if ($stable && $candidate===$block) {
                    $this->lastSnapshot=$snapshot;
                    $this->verified++;
                    $this->events[]='FC03 0x1120 × 16 · Platz #'.$block[0].' zweimal bestätigt';
                    return;
                }
                $candidate=$stable ? $block : null;
                $next=hrtime(true)/1e9+self::POLL_SECONDS;
                $this->check($next<=$deadline,'Tarifauswahl nicht stabil bestätigt. Erneut lesen.');
                continue;
            }
            if ($direct===$target && $block===$target) {
                $this->lastSnapshot=$snapshot;
                $this->verified++;
                $state=$rule ? 'alle 16 Wörter identisch' : 'Soll '.$target.' Ist '.$direct;
                $this->events[]=sprintf('FC03 0x%04X × %d · %s · beide Abfragen gleich · %d Prüfungen in %.1f s · %s',
                    $address,count($expected),$state,$checks,hrtime(true)/1e9-$start,
                    $silent ? 'vollständig bestätigt ohne Quittung' : 'Sollwerte bestätigt');
                $this->stage($step.' · Nachprüfung');
                return;
            }
            // Only old/target values and a pending rule commit may settle.
            foreach ([$direct,$block] as $value) {
                if ($value===$target) continue;
                if ($rule) {
                    $delta=$this->pendingRule($value,$expected,$before['tou']);
                } else {
                    $delta=sprintf('0x1110 Soll %d Ist %d',$target,$value);
                    if ($value!==$before['mode']) {
                        $this->failComparison($step.' · Unerwarteter Modus '.$delta,$before,[$key=>$target],[$key=>$value]);
                    }
                }
                $actual=$value;
            }
            if ($direct!==$block) {
                $one=(array)$direct;
                $all=(array)$block;
                $j=array_key_first(array_diff_assoc($one,$all));
                $difference=sprintf('0x%04X Direkt %d Block %d',$address+$j,$one[$j],$all[$j]);
                if (++$conflicts===1) $this->events[]='FC03 widersprüchlich · '.$difference;
                $delta.=' · '.$difference;
            }
            if ($checks===1) $this->events[]=$rule ? 'FC03 0x1120 × 16 · Übernahme ausstehend · '.$delta :
                'FC03 0x1110 · bisheriger Modus '.$before['mode'].' · warte auf '.$target;
            $now=hrtime(true)/1e9;
            if ($now>=$deadline || $next>=$deadline) break;
            do { $next+=self::POLL_SECONDS; } while ($next<=$now);
            $next=min($deadline,$next);
        } while (true);
        $this->failComparison(sprintf('%s · Rücklesung abweichend nach %d s · %s · %d Prüfungen',
            $step,self::WAIT_SECONDS,$delta,$checks),$before,[$key=>$target],[$key=>$actual]);
    }

    private function writeChecked(int $a, array $words, array $expected, array $before): void
    {
        $n=count($words);
        $this->check(count($expected)===$n,'Unvollständige Prüfdaten');
        $this->check(($a===0x1110 && $n===1 && $expected===$words && in_array($words[0],[0,1,2,4],true))
            || ($a===0x1044 && $n===16 && $this->validSeasonBlock($words,$expected,$before))
            || ($a===0x106A && $n===2 && $words===$expected && isset($before['pcc'])
                && $words!==$before['pcc'] && is_int($words[1])
                && (($words[0]===0 && $words[1]===$before['pcc'][1])
                    || ($words[0]===1 && $words[1]>=1 && $words[1]<=65535)))
            || ($a===0x1120 && $n===1 && $words===$expected && in_array($words[0],[0,1,2,3],true)
                && $words[0]!==$before['tou'][0])
            || ($a===0x1120 && $n===16 && in_array($words[0],[0,1,2,3],true)
                && $words[0]===$before['tou'][0] && $words[15]===1
                && $expected===array_replace($words,[15=>0])),
            'Registerblock gesperrt');
        $header = pack('Cnn',16,$a,$n);
        $start=hrtime(true)/1e9;
        $this->tidRecovered=false;
        $silent=false;
        try {
            $this->exchange($header.pack('C',2*$n).pack('n*',...$words));
        } catch (SofarEmptyReplyTimeout | SofarForeignTransaction $timeout) {
            $this->reconnectForVerification($timeout);
            $silent=true;
        }
        if ($a===0x106A) $this->verifyPcc($before,$expected,$start);
        elseif ($a===0x1044) $this->verifySeasonBlock($before,$expected,$start);
        else $this->waitForChange($a,$expected,$before,$silent,$start);
    }
}

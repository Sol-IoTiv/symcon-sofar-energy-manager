<?php

require_once __DIR__.'/GridCharge.php';

/** Modbus TCP for the checked HYD SP2 generation. No arbitrary write API. */
final class SofarDevice
{
    use SofarGridCharge;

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
        $this->unit = $unit;
        $this->sock = @stream_socket_client("tcp://".$host.":".$port, $eno, $error, 3);
        $this->check(is_resource($this->sock), 'Keine Antwort vom Gateway');
        stream_set_timeout($this->sock, 3);
    }
    function close(): void {
        if (is_resource($this->sock)) fclose($this->sock);
    }
    private function receive(int $size): string {
        $s='';
        while (strlen($s)<$size) {
            $b=fread($this->sock,$size-strlen($s));
            $this->check(is_string($b) && $b!=='','Antwort fehlt oder ist unvollständig');
            $s.=$b;
        }
        return $s;
    }
    private function exchange(string $pdu): string {
        $raw=pack('nnnC',++$this->tx,0,strlen($pdu)+1,$this->unit).$pdu;
        $this->check(fwrite($this->sock,$raw)===strlen($raw),'Übertragung unvollständig');
        $h=unpack('ntx/nprotocol/nlength/Cunit',$this->receive(7));
        $this->check($h['tx']===$this->tx && !$h['protocol'] && $h['unit']===$this->unit && $h['length']>=3 && $h['length']<=254,'Modbus-Kopf ungültig');
        $resp=$this->receive($h['length']-1);
        if (ord($resp[0])===(ord($pdu[0])|128)) throw new RuntimeException('Modbus-Ausnahme '.ord($resp[1]));
        $this->check($resp[0]===$pdu[0],'Falscher Funktionscode');
        return $resp;
    }
    function read(int $address, int $count): array {
        $r=$this->exchange(pack('Cnn',3,$address,$count));
        $this->check(ord($r[1])===2*$count && strlen($r)===2+2*$count,'Ungültige Registeranzahl');
        return array_values(unpack('n*',substr($r,2)));
    }
    function snapshot(): array {
        $identity=pack('n*',...$this->read(0x445,22));
        $this->check(substr($identity,0,3)==='SP2' && strlen(trim(substr($identity,0,16),"\x00 "))===14 &&
            substr($identity,16)==='V0010V1212020V1212020V121202' && $this->read(0x44,1)[0]===0x0124,
            'Anderes Gerät oder andere Firmware. Neu prüfen.');
        $mode=$this->read(0x1110,36);
        return ['device'=>hash('sha256',$identity),'mode'=>$mode[0],
            'timing'=>array_slice($mode,1,15),'tou'=>array_slice($mode,16,16),
            'peak'=>array_slice($mode,32,4),'bat'=>$this->read(0x1044,19)];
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
        $plan = $this->plan($this->snapshot(),$input);
        $this->check(hash_equals($plan['hash'],$hash),'Gerät oder Einstellungen geändert. Neue Vorschau nötig.');
        $a = $plan['address'];
        $n = count($plan['words']);
        $this->check(($a === 0x1110 && $n === 1) || ($a === 0x1120 && $n === 16),'Registerblock gesperrt');
        $state = $this->read(0x0404,1)[0];
        $this->check(in_array($state,[0,2],true),'Wechselrichter nicht in Warte- oder Netzbetrieb');
        $this->check($until >= time() && $until <= time()+60,'Vorschau abgelaufen');
        $this->writeChecked($a,$plan['words'],$plan['expected']);
        return 'Rücklesung bestätigt · '.$plan['label'];
    }

    private function writeChecked(int $a, array $words, array $expected): void
    {
        $n=count($words);
        $this->check(($a===0x1110 && $n===1 && in_array($words[0],[0,1,2,4],true))
            || ($a===0x1120 && $n===16 && $words[0]===0 && $words[15]===1),
            'Registerblock gesperrt');
        $header = pack('Cnn',16,$a,$n);
        $response = $this->exchange($header.pack('C',2*$n).pack('n*',...$words));
        $this->check($response === $header,'Schreibantwort unklar. Istwerte prüfen.');
        for ($i=0; $i<5; $i++) {
            usleep(500000);
            $actual = $this->read($a,$n);
            if ($n>1 && $actual[15]>1) throw new RuntimeException('Sofar meldet Fehler '.$actual[15]);
            if ($actual === $expected) return;
        }
        throw new RuntimeException('Rücklesung abweichend. Am Gerät prüfen.');
    }
}

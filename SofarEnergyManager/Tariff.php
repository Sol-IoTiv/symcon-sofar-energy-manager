<?php

/** Persistent, user-edited SOFAR charging rules. No periodic writes. */
trait SofarTariff
{
    private static function tariffDate(int $word): string
    {
        return sprintf('%02d.%02d.', $word & 255, $word >> 8);
    }

    private function dateWord(string $date): int
    {
        $this->check((bool)preg_match('/^(\d{1,2})\.(\d{1,2})\.?$/D',trim($date),$m)
            && checkdate((int)$m[2],(int)$m[1],2000),'Datum als TT.MM. eingeben');
        return ((int)$m[2]<<8) | (int)$m[1];
    }

    private function timeWord(string $time): int
    {
        $this->check((bool)preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/D',trim($time),$m),
            'Uhrzeit als HH:MM eingeben');
        return ((int)$m[1]<<8) | (int)$m[2];
    }

    public function tariffLabel(array $t): string
    {
        $days=[];
        foreach (['Mo','Di','Mi','Do','Fr','Sa','So'] as $i=>$day) {
            if ($t[9] & (1<<$i)) $days[]=$day;
        }
        $week=$t[9]===127 ? 'täglich' : ($days ? implode(' ',$days) : 'keine Tage');
        return '#'.$t[0].($t[1]?' an ':' aus ').$this->clock($t[2]).'–'.$this->clock($t[3]).
            ' · '.$t[4].' % · '.$this->watts($t,5).' W · '.self::tariffDate($t[7]).'–'.
            self::tariffDate($t[8]).' · '.$week;
    }

    private function standardTariff(array $d): void
    {
        $t=$d['tou'];
        $this->check(in_array($t[0],[0,1,2,3],true) && in_array($t[1],[0,1],true)
            && array_slice($t,10)===[0,0,0,0,0,0],
            'Nur Laderegeln 0–3 ohne Zusatzfunktionen und ohne laufende Übernahme bearbeiten');
    }

    /** Read the current slot directly and in the full block. Never select here. */
    public function readTariff(): array
    {
        $d=$this->snapshot();
        $t=$this->read(0x1120,16);
        $this->requireSnapshot($d,['tou'=>$d['tou']],['tou'=>$t],'Tarifabfragen widersprüchlich');
        return $d;
    }

    private function tariffWriteReady(array $d): void
    {
        $this->check(in_array($d['mode'],[0,1],true) && $d['tou'][15]===0
            && $d['bat'][15]===0 && $d['timing'][14]===0,'Betriebsart oder laufende Übernahme prüfen');
        $this->check(in_array($this->read(0x0404,1)[0],[0,2],true),
            'Wechselrichter nicht in Warte- oder Netzbetrieb');
        $this->requireSnapshot($d,$d,$this->snapshot(),'Gerät oder Einstellungen geändert');
    }

    /** One word selects the device's editing slot. It does not activate or commit a rule. */
    public function selectTariff(int $slot): array
    {
        $this->check($slot>=0 && $slot<=3,'Tarifplatz 0–3 wählen');
        $d=$this->readTariff();
        if ($slot===$d['tou'][0]) return $d;
        $this->tariffWriteReady($d);
        $this->stage('Tarifplatz #'.$slot.' auswählen');
        $this->writeChecked(0x1120,[$slot],[$slot],$d);
        return $this->lastSnapshot;
    }

    public function tariffFields(array $t): array
    {
        return [$t[0],(bool)$t[1],$this->clock($t[2]),$this->clock($t[3]),$t[4],
            $this->watts($t,5),self::tariffDate($t[7]),self::tariffDate($t[8]),
            ...array_map(static fn($i)=>(bool)($t[9] & (1<<$i)),range(0,6))];
    }

    private function tariffWords(array $fields): array
    {
        $this->check(array_keys($fields)===range(0,14),'Alle Tariffelder ausfüllen');
        [$id,$enabled,$from,$to,$soc,$watts,$first,$last]=$fields;
        $this->check(is_int($id) && $id>=0 && $id<=3 && is_bool($enabled)
            && is_string($from) && is_string($to) && is_string($first) && is_string($last),
            'Ungültige Tarifeingaben');
        $this->check(is_int($soc) && $soc>=30 && $soc<=100,'Ladeziel 30–100 %');
        $this->check(is_int($watts) && $watts>=100 && $watts<=5000,'Ladeleistung 100–5.000 W');
        $begin=$this->timeWord($from);
        $end=$this->timeWord($to);
        $this->check($begin<$end,'Beginn vor Ende wählen. Über Mitternacht zwei Regeln verwenden.');
        $mask=0;
        foreach (array_slice($fields,8) as $i=>$day) {
            $this->check(is_bool($day),'Wochentag ungültig');
            if ($day) $mask |= 1<<$i;
        }
        $this->check($mask!==0,'Mindestens einen Wochentag auswählen');
        return [$id,(int)$enabled,$begin,$end,$soc,$watts>>16,$watts&65535,
            $this->dateWord($first),$this->dateWord($last),$mask,0,0,0,0,0,0];
    }

    /** Tasks: 0 = save one slot, 1 = enable TOU, 2 = return to self-use. */
    public function tariffPlan(array $d, array $input): array
    {
        $this->check(array_keys($input)===range(0,15) && in_array($input[0],[0,1,2],true),
            'Tarifaktion prüfen');
        $task=$input[0];
        $t=$d['tou'];
        $this->check($input[1]===$t[0],'Gewählten Tarifplatz zuerst am Gerät laden');
        if ($task===2) {
            $this->check($d['mode']===1,'Rückkehr nur aus Tarifzeit');
            $expected=[0];
            $label='Tarifzeit → Eigenverbrauch · alle Tarifregeln bleiben gespeichert';
        } else {
            $this->check($d['mode']===0,'Zuerst auf Eigenverbrauch wechseln');
            $this->standardTariff($d);
            $rule=$this->tariffWords(array_slice($input,1));
            if ($task===0) {
                $this->check($rule!==$t,'Keine Änderung · kein EEPROM-Schreibvorgang');
                $expected=$rule;
                $label='Im EEPROM speichern · '.$this->tariffLabel($t).' → '.$this->tariffLabel($rule).
                    ' · Betriebsart bleibt Eigenverbrauch';
            } else {
                $this->check($rule===$t && $t[1]===1,'Zuerst eine gespeicherte, eingeschaltete Laderegel laden');
                $this->controllerTime();
                $expected=[1];
                $label='Eigenverbrauch → Tarifzeit · '.$this->tariffLabel($t).
                    ' · Auch andere freigegebene Regeln können laden. Niedrigste Nummer hat Vorrang.';
            }
        }
        return ['label'=>$label,'expected'=>$expected,'hash'=>hash('sha256',serialize([$d,$input,$expected]))];
    }

    public function confirmTariff(array $input,string $hash,int $until): array
    {
        $d=$this->readTariff();
        $plan=$this->tariffPlan($d,$input);
        $this->check(hash_equals($plan['hash'],$hash),'Tarif oder Gerätestand geändert. Erneut laden.');
        $this->tariffWriteReady($d);
        $this->check(time()<=$until && $until<=time()+60,'Tarifvorschau abgelaufen');
        $expected=$plan['expected'];
        if ($input[0]===0) {
            $this->stage('Tarifregel #'.$expected[0].' speichern');
            $this->setRule($expected,$d);
        } else {
            $this->stage('Betriebsart '.self::MODES[$expected[0]]);
            $this->writeChecked(0x1110,$expected,$expected,$d);
        }
        return $this->lastSnapshot;
    }
}

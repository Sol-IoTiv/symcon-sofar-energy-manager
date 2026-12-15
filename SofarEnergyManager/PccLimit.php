<?php

/** SOFAR grid purchase control. Neither a tariff nor peak shaving. */
trait SofarPccLimit
{
    public function pccWords(): array
    {
        $pcc=$this->read(0x106A,2);
        $this->check(in_array($pcc[0],[0,1],true),'Unbekannte PCC-Freigabe');
        return $pcc;
    }

    public function readPcc(): array
    {
        $d=$this->snapshot();
        $d['meter']=$this->read(0x1060,1)[0];
        $d['pcc']=$this->pccWords();
        return $d;
    }

    public static function pccLabel(array $words): string
    {
        return ($words[0] ? 'aktiv' : 'aus').' · '.($words[1]*100).' W';
    }

    public static function pccReading(array $words,?int $gridWatts): string
    {
        $label=self::pccLabel($words);
        if ($gridWatts===null) return $label.' · Netzleistung nicht aktuell';
        $import=max(0,-$gridWatts);
        $label.=' · Bezug '.$import.' W';
        if ($gridWatts>0) $label.=' · Einspeisung '.$gridWatts.' W';
        if (!$words[0]) return $label.' · keine aktive Grenze';
        $difference=$words[1]*100-$import;
        return $label.($difference<0 ? ' · '.(-$difference).' W über der Grenze' :
            ' · zusätzlich verfügbarer Netzbezug '.$difference.' W');
    }

    public function pccPlan(array $d,array $input): array
    {
        $this->check(array_keys($input)===[0,1] && is_bool($input[0]) && is_int($input[1]),
            'Freigabe und ganze Watt angeben');
        [$enabled,$watts]=$input;
        $old=$d['pcc'];
        $this->check(in_array($d['mode'],[0,1],true) && $d['tou'][15]===0
            && $d['bat'][15]===0 && $d['timing'][14]===0,'Betriebsart oder laufende Übernahme prüfen');
        if ($enabled) {
            $this->check(in_array($d['meter'],[1,2],true),'Zähler oder Stromwandler am Netzanschluss erforderlich');
            $this->check($watts>=100 && $watts<=6553500 && $watts%100===0,
                'Positive Bezugsgrenze in 100-W-Schritten eingeben');
        }
        $target=[(int)$enabled,$enabled ? intdiv($watts,100) : $old[1]];
        $this->check($old!==$target,'Keine Änderung · kein Schreibvorgang');
        $label='Netzbezugsgrenze '.self::pccLabel($old).' → '.self::pccLabel($target).
            ($enabled ? '' : ' · gespeicherter Wert bleibt erhalten').
            ' · Betriebsart bleibt '.self::MODES[$d['mode']];
        return ['label'=>$label,'expected'=>$target,'hash'=>hash('sha256',serialize([$d,$input,$target]))];
    }

    public function confirmPcc(array $input,string $hash,int $until): array
    {
        $d=$this->readPcc();
        $plan=$this->pccPlan($d,$input);
        $this->check(hash_equals($plan['hash'],$hash),'Gerät oder Einstellungen geändert. Neue Vorschau erforderlich.');
        $this->check(in_array($this->read(0x0404,1)[0],[0,2],true),'Kein Warte- oder Netzbetrieb');
        $this->requireSnapshot($d,$d,$this->readPcc(),'PCC-Konfiguration vor dem Schreiben geändert');
        $this->check($until>=time() && $until<=time()+60,'Vorschau abgelaufen');
        $this->stage('Netzbezugsgrenze speichern');
        $this->writeChecked(0x106A,$plan['expected'],$plan['expected'],$d);
        return $plan['expected'];
    }

    // Only FC03 after sending the two words, including on a missing acknowledgement.
    private function verifyPcc(array $before,array $target,float $start): void
    {
        $expected=array_replace($before,['pcc'=>$target]);
        $deadline=$start+self::WAIT_SECONDS;
        $matches=0;
        do {
            try {
                $actual=$this->snapshotRaw();
                $actual['meter']=$this->readRaw(0x1060,1)[0];
                $actual['pcc']=$this->readRaw(0x106A,2);
            } catch (SofarForeignTransaction $e) {
                if (hrtime(true)/1e9 >= $deadline) throw $e;
                $this->reconnectForVerification($e);
                $matches=0;
                continue;
            }
            if (array_replace($actual,['pcc'=>$before['pcc']])!==$before) {
                $this->failComparison('Weitere Einstellungen geändert',$before,$expected,$actual);
            }
            foreach ($target as $index=>$word) {
                if (!in_array($actual['pcc'][$index],[$word,$before['pcc'][$index]],true)) {
                    $this->failComparison('Unerwarteter PCC-Wert',$before,$expected,$actual);
                }
            }
            $matches=$actual===$expected ? $matches+1 : 0;
            if ($matches===2) {
                $this->verified++;
                $this->events[]='FC03 0x106A × 2 · zweimal bestätigt · '.self::pccLabel($target);
                return;
            }
            if (hrtime(true)/1e9+self::POLL_SECONDS>$deadline) {
                if ($matches) throw new RuntimeException('PCC nur einmal bestätigt. Gerätestand prüfen.');
                $this->failComparison('PCC-Übernahme nicht bestätigt',$before,$expected,$actual);
            }
            sleep(self::POLL_SECONDS);
        } while (true);
    }
}

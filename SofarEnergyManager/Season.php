<?php

/** User-confirmed seasonal profiles for SP2. Never called by the timer. */
trait SofarSeason
{
    public static function seasonState(array $d): string
    {
        return (self::MODES[$d['mode']]??'Unbekannter Modus').' · Reserve Netz '.(100-$d['bat'][9]).
            ' % · Insel '.(100-$d['bat'][10]).' %';
    }

    public function seasonPlan(array $d,array $input): array
    {
        $this->check(array_keys($input)===[0,1] && in_array($input[0],[1,2],true) && is_int($input[1]),
            'Sommer oder Winter auswählen');
        [$profile,$reserve]=$input;
        $winter=$profile===2;
        $b=$d['bat'];
        $this->check(in_array($d['mode'],[0,1],true) && $d['tou'][15]===0 && $d['timing'][14]===0,
            'Nur aus Eigenverbrauch oder Tarifzeit ohne laufende Übernahme');
        $this->check(array_slice($b,0,3)===[0,1,1] && $b[15]===0 && $b[9]>=1 && $b[9]<=$b[10]
            && $b[10]<=90 && $b[14]>=5 && $b[14]<=$b[10] && $b[7]>0 && $b[8]>0 && $b[11]>0 && $b[12]>0,
            'Batterie 1, Profil, Grenzwerte und Übernahmestatus am Gerät prüfen');
        $this->check($reserve>=100-$b[10] && $reserve<=99 && $reserve>=($winter?30:10),
            'Netzreserve muss mindestens der Inselreserve entsprechen. Winter 30–99 %, Sommer 10–99 %.');
        $steps=[];
        $winterInfo='';
        if ($winter) {
            $t=$d['tou'];
            $this->standardTariff($d);
            $this->check($t[0]===0 && $t[1]===1 && $t[4]===$reserve &&
                $this->tariffWords($this->tariffFields($t))===$t,
                'Für Winter freigegebene Regel 0 mit passendem SOC-Ziel laden. Bei Bedarf separat anpassen.');
            $this->controllerTime();
            $winterInfo=' · '.$this->tariffLabel($t).' · Alle freigegebenen Regeln können Netzstrom beziehen.';
        }
        $change=$b[9]!==100-$reserve;
        if ($d['mode']===1 && (!$winter || $change)) $steps[]=['mode',0];
        if ($change) $steps[]=['dod',100-$reserve];
        if ($winter && ($d['mode']===0 || $change)) $steps[]=['mode',1];
        $this->check(!empty($steps),'Profil bereits eingestellt · kein Schreibvorgang');
        $labels=[];
        foreach ($steps as [$type,$value]) {
            $labels[]=$type==='mode' ? self::MODES[$value] : 'Netzreserve '.$reserve.' % (DOD '.$value.' %)';
        }
        $label=($winter?'Winter':'Sommer').' · Ist '.self::seasonState($d).
            ' · Schritte in Reihenfolge · '.implode(' → ',$labels).' · Inselreserve bleibt unverändert'.
            ' · PCC '.self::pccLabel($d['pcc']).$winterInfo;
        return ['label'=>$label,'steps'=>$steps,'hash'=>hash('sha256',serialize([$d,$input,$steps]))];
    }

    /** Single 16-word commit. Preserve all fields except on-grid DOD and the commit bit. */
    private function validSeasonBlock(array $words,array $expected,array $before): bool
    {
        $b=$before['bat'];
        return count($b)===19 && $before['mode']===0 && array_slice($b,0,3)===[0,1,1]
            && $b[15]===0 && $expected[9]!==$b[9] && is_int($expected[9])
            && $expected[9]>=1 && $expected[9]<=$b[10] && $b[10]<=90
            && $expected===array_replace(array_slice($b,0,16),[9=>$expected[9]])
            && $words===array_replace($expected,[15=>1]);
    }

    private function verifySeasonBlock(array $before,array $target,float $start): void
    {
        $expected=$before;
        $expected['bat'][9]=$target[9];
        $deadline=$start+self::WAIT_SECONDS;
        $matches=0;
        do {
            try {
                [$direct,$actual]=$this->readPair(0x1044,16,true);
            } catch (SofarForeignTransaction $e) {
                if (hrtime(true)/1e9 >= $deadline) throw $e;
                $this->reconnectForVerification($e);
                $matches=0;
                continue;
            }
            foreach ([$actual,array_replace($actual,['bat'=>array_replace($actual['bat'],$direct)])] as $seen) {
                $normalized=$seen;
                $normalized['bat'][9]=$before['bat'][9];
                $normalized['bat'][15]=0;
                if ($normalized!==$before || !in_array($seen['bat'][9],[$target[9],$before['bat'][9]],true)
                    || !in_array($seen['bat'][15],[0,1],true)) {
                    $this->failComparison('Batterie oder Konfiguration abweichend',$before,$expected,$seen);
                }
            }
            $matches=($actual===$expected && $direct===$target) ? $matches+1 : 0;
            if ($matches===2) {
                $this->verified++;
                $this->lastSnapshot=$actual;
                $this->events[]='FC03 0x1044 · 16 und 19 Wörter zweimal bestätigt · DOD '.$target[9].' %';
                return;
            }
            if (hrtime(true)/1e9+self::POLL_SECONDS>$deadline) {
                if ($actual!==$expected) $this->failComparison('Batterieübernahme nicht bestätigt',$before,$expected,$actual);
                if ($direct!==$target) $this->failComparison('Batterie-Direktabfrage abweichend',$before,$expected,$seen);
                throw new RuntimeException('Batterie nur einmal bestätigt. Gerätestand prüfen.');
            }
            sleep(self::POLL_SECONDS);
        } while (true);
    }

    public function confirmSeason(array $input,string $hash,int $until): array
    {
        $d=$this->readPcc();
        $plan=$this->seasonPlan($d,$input);
        $this->check(hash_equals($plan['hash'],$hash),'Gerät oder Einstellungen geändert. Neue Vorschau nötig.');
        $this->check($until>=time() && $until<=time()+60,'Vorschau abgelaufen');
        foreach ($plan['steps'] as [$type,$value]) {
            $this->stage('Saison · '.($type==='mode' ? self::MODES[$value] : 'Entladetiefe Netz'));
            $this->requireSnapshot($d,$d,$this->readPcc(),'Vor Teilschritt geändert');
            $this->check(in_array($this->read(0x0404,1)[0],[0,2],true),'Kein Warte- oder Netzbetrieb');
            $before=$d;
            unset($before['meter'],$before['pcc']);
            if ($type==='mode') {
                $this->writeChecked(0x1110,[$value],[$value],$before);
                $d['mode']=$value;
            } else {
                $this->check($this->read(0x1044,16)===array_slice($d['bat'],0,16),'Batterie-Direktabfrage abweichend');
                $target=array_replace(array_slice($d['bat'],0,16),[9=>$value]);
                $this->writeChecked(0x1044,array_replace($target,[15=>1]),$target,$before);
                $d['bat'][9]=$value;
            }
            $this->requireSnapshot($before+['meter'=>$d['meter'],'pcc'=>$d['pcc']],$d,$this->readPcc(),
                'Nach Teilschritt abweichend. Weitere Schritte gesperrt.');
        }
        return $d;
    }
}

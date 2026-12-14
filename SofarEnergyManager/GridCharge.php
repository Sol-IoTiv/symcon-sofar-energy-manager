<?php

/** A user-started, bounded charge. No daemon can enter tariff mode. */
trait SofarGridCharge
{
    private function controllerTime(): DateTimeImmutable
    {
        [$y,$m,$d,$h,$i,$s] = $this->read(0x042C,6);
        $this->check($y<=99 && checkdate($m,$d,2000+$y) && $h<24 && $i<60 && $s<60,
            'Ungültige Geräteuhr');
        $rtc = (new DateTimeImmutable())->setDate(2000+$y,$m,$d)->setTime($h,$i,$s);
        $this->check(abs(time()-$rtc->getTimestamp())<=120,'Geräteuhr oder Zeitzone prüfen');
        return $rtc;
    }

    private function batterySOC(): int
    {
        $soc = $this->read(0x0608,1)[0];
        $mean = $this->read(0x0668,1)[0];
        $this->check($soc>=1 && $soc<=100 && $mean>=1 && $mean<=100 && abs($mean-$soc)<=2,
            'Batterie-SOC und Gesamt-SOC prüfen');
        return max($mean,$soc);
    }

    private function readyForCharge(): int
    {
        $this->check(in_array($this->read(0x0404,1)[0],[0,2],true),'Kein Warte- oder Netzbetrieb');
        $soc = $this->batterySOC();
        $this->check($soc<80,'Ladeziel bereits erreicht');
        $limit = $this->read(0x0644,1)[0];
        $this->check($limit>0 && $limit<65535,'Keine plausible Ladefreigabe vom BMS');
        return $soc;
    }

    public function gridPlan(array $d, int $days): array
    {
        $t = $d['tou'];
        $this->check(in_array($days,[0,1],true),'Endtag ungültig');
        $this->check($d['mode']===0 && $t[0]===0 && $t[1]===0 && $d['bat'][0]===0
            && $d['bat'][15]===0 && $d['timing'][14]===0 && array_slice($t,10)===[0,0,0,0,0,0],
            'Eigenverbrauch und deaktivierte Tarifregel 0 ohne Sonderfunktionen erforderlich');
        $this->check($t[4]>=30 && $t[4]<=100 && $this->watts($t,5)===1000
            && $this->clock($t[2])!==$this->clock($t[3]) && $t[9]>=1 && $t[9]<=127,
            'Vorhandene Tarifregel prüfen. Für diesen Stand muss 1.000 W hinterlegt sein.');
        foreach ([$t[7],$t[8]] as $md) {
            $this->check(checkdate($md>>8,$md&255,2000),'Ungültiges Tarifdatum');
        }
        $this->check($d['bat'][9]===20 && $d['bat'][10]===90,'Entladegrenzen prüfen. Erwartet DOD 20 / EOD 90.');
        $rtc = $this->controllerTime();
        $soc = $this->readyForCharge();
        $end = $rtc->modify("+$days day")->setTime(23,59);
        $this->check($end->getTimestamp()>time()+300 && $rtc->format('Y')===$end->format('Y'),
            'Anderen Endtag wählen. Kein Start über den Jahreswechsel oder kurz vor Zeitende.');
        $dateWord = static fn($dt) => ((int)$dt->format('n')<<8) | (int)$dt->format('j');
        $week = 1<<((int)$rtc->format('N')-1) | 1<<((int)$end->format('N')-1);
        // Date and weekday limit the device rule itself, even without the Symcon timer.
        $rule = [0,1,0,(23<<8)|59,80,0,1000,$dateWord($rtc),$dateWord($end),$week,0,0,0,0,0,0];
        $job = ['device'=>$d['device'],'old'=>$t,'rule'=>$rule,'end'=>$end->getTimestamp(),'phase'=>'arming'];
        return ['job'=>$job,'hash'=>hash('sha256',serialize([$job,$d])),
            'label'=>'SOC '.$soc.' % → 80 % · 1.000 W · bis '.$end->format('d.m.Y H:i').
                ' · Regel 0 vorübergehend aktiv, Eigenverbrauch → Tarifzeit → Eigenverbrauch'];
    }

    private function setRule(array $rule, array $before): void
    {
        $this->check(count($rule)===16 && $rule[0]===0 && $rule[15]===0,'Ungültige Regel');
        $words=$rule;
        $words[15]=1;
        $this->writeChecked(0x1120,$words,$rule,$before);
    }

    public function startGrid(int $days, string $hash, int $until, callable $save): string
    {
        $d=$this->snapshot();
        $plan=$this->gridPlan($d,$days);
        $this->check(hash_equals($plan['hash'],$hash) && time()<=$until && $until<=time()+60,
            'Vorschau abgelaufen oder Geräteeinstellungen geändert');
        $job=$plan['job'];
        $this->requireSnapshot($d,$d,$this->snapshot(),'Instabile Ausgangswerte. Erneut prüfen.');
        $save($job); // Persist the original before the first write.
        $this->stage('Tarifregel 0 aktivieren');
        $this->setRule($job['rule'],$d);
        $before=$d;
        $d['tou']=$job['rule'];
        $this->requireSnapshot($before,$d,$this->snapshot(),'Regel oder Modus abweichend');
        $this->readyForCharge();
        $this->check(time()<=$until,'Bestätigung abgelaufen');
        $this->stage('Tarifzeit einschalten');
        $this->writeChecked(0x1110,[1],[1],$d);
        $job['phase']='running';
        $save($job);
        return 'Netzladung angefordert · '.$plan['label'];
    }

    /** Polling can only read, finish, or unwind a previously confirmed job. */
    public function watchGrid(array $job, bool $stop, callable $save): string
    {
        $d=$this->snapshot();
        $this->check($job['device']===$d['device'],'Anderes Gerät. Kein Schreiben.');
        if ($d['mode']===0 && $d['tou']===$job['old']) {
            $save([]);
            return 'Eigenverbrauch und ursprüngliche Regel bereits aktiv';
        }
        $this->check($d['tou']===$job['rule'] && in_array($d['mode'],[0,1],true),
            'Externe Änderung. Automatische Rückstellung gesperrt. Gerät prüfen.');
        $phase=$job['phase'];
        $why='Start unterbrochen';
        if ($stop) $why='Manueller Stopp';
        elseif ($phase==='running' && $d['mode']===1) {
            if (time()>=$job['end']) $why='Zeitende';
            else {
                $soc=$this->batterySOC();
                if ($soc>=80) $why='Ladeziel erreicht';
                elseif (!in_array($this->read(0x0404,1)[0],[0,1,2],true)) $why='Betriebszustand geändert';
                else return 'Tarifzeit aktiv · SOC '.$soc.' / 80 % · Ende '.date('d.m. H:i',$job['end']);
            }
        } elseif ($phase==='running') $why='Eigenverbrauch erkannt';
        elseif ($phase!=='arming') $why='Rückstellung';
        $this->requireSnapshot($d,$d,$this->snapshot(),'Instabile Rücklesung. Kein Schreiben.');
        if ($d['mode']===1) {
            $this->check($stop || !in_array($phase,['resetMode','resetRule'],true),
                'Moduswechsel unbestätigt. Am Gerät prüfen und Stopp manuell bestätigen.');
            $job['phase']='resetMode';
            $save($job);
            $this->stage('Eigenverbrauch wiederherstellen');
            $this->writeChecked(0x1110,[0],[0],$d);
        }
        $before=$d;
        $d=$this->snapshot();
        $this->requireSnapshot($before,['device'=>$job['device'],'mode'=>0,'tou'=>$job['rule']],
            ['device'=>$d['device'],'mode'=>$d['mode'],'tou'=>$d['tou']],'Vor Rückstellung der Regel Gerät prüfen');
        $this->check($stop || $phase!=='resetRule','Regel unbestätigt. Am Gerät prüfen und Stopp manuell bestätigen.');
        $job['phase']='resetRule';
        $save($job);
        $this->stage('Tarifregel 0 wiederherstellen');
        $this->setRule($job['old'],$d);
        $before=$d;
        $d=$this->snapshot();
        $this->requireSnapshot($before,['device'=>$job['device'],'mode'=>0,'tou'=>$job['old']],
            ['device'=>$d['device'],'mode'=>$d['mode'],'tou'=>$d['tou']],'Rückstellung prüfen');
        $save([]);
        return $why.' · Eigenverbrauch und ursprüngliche Tarifregel bestätigt';
    }
}

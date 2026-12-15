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

    private function readyForCharge(int $watts, int $target, int $currentLimit): int
    {
        $this->check(in_array($this->read(0x0404,1)[0],[0,2],true),'Kein Warte- oder Netzbetrieb');
        $soc = $this->batterySOC();
        $this->check($soc<$target,'Ladeziel bereits erreicht');
        // Keep the existing SP2 plausibility check. Do not infer watts or BMS permission from it.
        $raw = $this->read(0x0644,1)[0];
        $this->check($raw>0 && $raw<65535,'Batteriewert 0x0644 prüfen');
        $voltage = $this->read(0x0604,1)[0];
        $this->check($voltage>0 && $voltage<65535 && $currentLimit>0 && $currentLimit<65535,
            'Batteriespannung oder Ladestromgrenze prüfen');
        // 0x0604 in 0.1 V and configured 0x104B in 0.01 A, not the live BMS limit.
        $this->check($watts*1000 <= $voltage*$currentLimit,'Leistung über der konfigurierten Ladestromgrenze');
        return $soc;
    }

    public function gridPlan(array $d, int $watts, int $target): array
    {
        $t = $d['tou'];
        $this->check($watts>=100 && $watts<=5000,'Akku-Ladeleistung zwischen 100 und 5.000 W wählen');
        $this->check($target>=30 && $target<=100,'Ladeziel zwischen 30 und 100 % wählen');
        $this->check($d['mode']===0 && $t[0]===0 && $t[1]===0 && $d['bat'][0]===0
            && $d['bat'][15]===0 && $d['timing'][14]===0 && array_slice($t,10)===[0,0,0,0,0,0],
            'Eigenverbrauch und deaktivierte Tarifregel 0 ohne Sonderfunktionen erforderlich');
        $this->check($t[4]>=30 && $t[4]<=100 && $this->watts($t,5)>0 && $this->watts($t,5)<=5000
            && $this->clock($t[2])!==$this->clock($t[3]) && $t[9]>=1 && $t[9]<=127,
            'Vorhandene Tarifregel prüfen. Erwartet werden 1 bis 5.000 W.');
        foreach ([$t[7],$t[8]] as $md) {
            $this->check(checkdate($md>>8,$md&255,2000),'Ungültiges Tarifdatum');
        }
        $this->check($d['bat'][9]===20 && $d['bat'][10]===90,'Entladegrenzen prüfen. Erwartet DOD 20 / EOD 90.');
        $rtc = $this->controllerTime();
        $soc = $this->readyForCharge($watts,$target,$d['bat'][7]);
        $end = ($rtc->format('md')==='1231' ? $rtc : $rtc->modify('+1 day'))->setTime(23,59);
        $this->check($end->getTimestamp()>time()+300,'Kein Start kurz vor dem Jahreswechsel.');
        $dateWord = static fn($dt) => ((int)$dt->format('n')<<8) | (int)$dt->format('j');
        $week = 1<<((int)$rtc->format('N')-1) | 1<<((int)$end->format('N')-1);
        // Date and weekday limit the device rule itself, even without the Symcon timer.
        $rule = [0,1,0,(23<<8)|59,$target,$watts>>16,$watts&65535,$dateWord($rtc),$dateWord($end),$week,0,0,0,0,0,0];
        $job = ['device'=>$d['device'],'old'=>$t,'rule'=>$rule,'end'=>$end->getTimestamp(),'phase'=>'arming'];
        return ['job'=>$job,'hash'=>hash('sha256',serialize([$job,$d])),
            'label'=>'SOC '.$soc.' % → '.$target.' % · '.$watts.' W · bis '.$end->format('d.m.Y H:i').
                ' · Regel 0 vorübergehend aktiv, Eigenverbrauch → Tarifzeit → Eigenverbrauch'];
    }

    private function setRule(array $rule, array $before): void
    {
        $this->check(count($rule)===16 && $rule[0]===$before['tou'][0]
            && in_array($rule[0],[0,1,2,3],true) && $rule[15]===0,'Ungültige Regel');
        $words=$rule;
        $words[15]=1;
        $this->writeChecked(0x1120,$words,$rule,$before);
    }

    public function startGrid(int $watts, int $target, string $hash, int $until, callable $save): string
    {
        $d=$this->snapshot();
        $plan=$this->gridPlan($d,$watts,$target);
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
        $this->readyForCharge($watts,$target,$d['bat'][7]);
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
                $target=$job['rule'][4];
                if ($soc>=$target) $why='Ladeziel erreicht';
                elseif (!in_array($this->read(0x0404,1)[0],[0,1,2],true)) $why='Betriebszustand geändert';
                else return 'Tarifzeit aktiv · SOC '.$soc.' / '.$target.' % · Soll '.
                    $this->watts($job['rule'],5).' W · Ende '.date('d.m. H:i',$job['end']);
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

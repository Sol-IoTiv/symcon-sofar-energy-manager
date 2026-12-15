<?php

trait SofarTariffEditor
{
    private function tariffMessage(string $message): void
    {
        $this->SetValue('TariffStatus',date('d.m. H:i:s').' · '.$message);
        $this->UpdateFormField('TariffInfo','caption',$message);
    }

    private function tariffAction(SofarDevice $device,string $action,$value,?array $pending): void
    {
        $allowed=$this->ReadPropertyBoolean('ManualTests');
        $device->stage('Tarifverwaltung');
        if ($action==='TariffRead') {
            $d=$device->readTariff();
            $result='Gelesen';
        } elseif ($action==='TariffSelect') {
            $device->check($allowed,'Manuelles Schreiben ist gesperrt');
            $device->check(is_int($value),'Tarifplatz wählen');
            $d=$device->selectTariff($value);
            $result='Platz geladen';
        } else {
            $args=json_decode((string)$value,true);
            $device->check(is_array($args) && is_array($args[1]??null)
                && is_string($args[0]??null) && $args[0]!=='' && $args[0]===$this->GetBuffer('TariffLoaded'),
                'Zuerst den Tarifplatz laden');
            [$source,$input]=$args;
            if ($action==='TariffPreview') {
                $d=$device->readTariff();
                $device->check(hash_equals(hash('sha256',serialize($d)),$source),
                    'Gerätestand geändert. Tarifplatz neu laden.');
                $plan=$device->tariffPlan($d,$input);
                $this->tariffMessage($plan['label'].($allowed ? ' · 60 Sekunden gültig' : ' · Schreiben gesperrt'));
                if ($allowed) {
                    $this->SetBuffer('Pending',json_encode(['tariff'=>$input,'hash'=>$plan['hash'],'until'=>time()+60]));
                    $this->UpdateFormField('TariffConfirmButton','enabled',true);
                }
                return;
            }
            $device->check($action==='TariffConfirm' && $allowed,'Manuelles Schreiben ist gesperrt');
            $device->check(($pending['tariff']??null)===$input && ($pending['until']??0)>=time(),
                'Neue Tarifvorschau erforderlich');
            $d=$device->confirmTariff($input,$pending['hash'],$pending['until']);
            $result=$input[0]===0 ? 'Regel gespeichert und geprüft' : 'Betriebsart geprüft';
        }

        $t=$d['tou'];
        $this->rememberSettings($d);
        $fields=$device->tariffFields($t);
        $message=$result.' · '.(SofarDevice::MODES[$d['mode']]??'Sondermodus').' · '.$device->tariffLabel($t);
        if ($t[1]===0 && array_sum(array_slice($t,2))===0) {
            $fields=[$t[0],false,'00:00','23:59',80,1000,'01.01.','31.12.',...array_fill(0,7,true)];
            $message.=' · Leerer Platz. Formular zeigt einen unverbindlichen Entwurf.';
        }
        $names=['Slot','Enabled','From','To','SOC','Watts','First','Last','Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
        foreach ($names as $i=>$name) $this->UpdateFormField('Tariff'.$name,'value',$fields[$i]);
        $this->UpdateFormField('TariffTask','value',0);
        $source=hash('sha256',serialize($d));
        $this->SetBuffer('TariffLoaded',$source);
        $this->UpdateFormField('TariffSource','value',$source);
        $this->UpdateFormField('TariffEditor','visible',true);
        $this->tariffMessage($message);
        $this->SetValue('Mode',SofarDevice::MODES[$d['mode']]??'Unbekannt ('.$d['mode'].')');
        $this->SetValue('TariffTarget',$t[4]);
        $this->SetValue('Rules',$device->info($d));
        $this->UpdateFormField('ReadInfo','caption',date('H:i:s').' · '.$device->info($d));
    }
}

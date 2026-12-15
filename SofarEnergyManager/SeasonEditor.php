<?php

trait SofarSeasonEditor
{
    private function seasonMessage(string $message): void
    {
        $this->SetValue('SeasonStatus',date('d.m. H:i:s').' · '.$message);
        $this->UpdateFormField('SeasonInfo','caption',$message);
    }

    private function seasonAction(SofarDevice $device,string $action,$value,?array $pending): void
    {
        $device->stage('Saison prüfen');
        if ($action==='SeasonRead') {
            $d=$device->readPcc();
            [$timeout,$reaction]=$device->read(0x1184,2);
            $fallback=['Standby','vorherige Betriebsart'][$reaction]??'unbekannt';
            $message=SofarDevice::seasonState($d).' · PCC '.SofarDevice::pccLabel($d['pcc']).
                ' · Passiv-Timeout '.($timeout===0?'aus':'Rohwert '.$timeout.' · Rückfall '.$fallback);
        } else {
            $device->check(in_array($value,[1,2],true),'Sommer oder Winter auswählen');
            $input=[$value,$this->ReadPropertyInteger($value===1?'SummerReserve':'WinterReserve')];
            $enabled=$this->ReadPropertyBoolean('ManualTests') && $this->ReadPropertyBoolean('SeasonWrite');
            if ($action==='SeasonPreview') {
                $d=$device->readPcc();
                $this->rememberSettings($d);
                $plan=$device->seasonPlan($d,$input);
                $this->seasonMessage($plan['label'].($enabled?' · 60 Sekunden gültig':' · Saisonwechsel gesperrt'));
                if ($enabled) {
                    $this->SetBuffer('Pending',json_encode(['season'=>$input,'hash'=>$plan['hash'],'until'=>time()+60]));
                    $this->UpdateFormField('SeasonConfirmButton','enabled',true);
                }
                return;
            }
            $device->check($enabled && $action==='SeasonConfirm','Saisonwechsel gesperrt');
            $device->check(($pending['season']??null)===$input && ($pending['until']??0)>=time(),
                'Neue Saisonvorschau erforderlich');
            $d=$device->confirmSeason($input,$pending['hash'],$pending['until']);
            $message='Saisonwechsel bestätigt · '.SofarDevice::seasonState($d);
            $this->SetBuffer('TariffLoaded','');
            $this->UpdateFormField('TariffEditor','visible',false);
        }
        $this->rememberSettings($d);
        $this->SetValue('Mode',SofarDevice::MODES[$d['mode']]??'Unbekannt');
        $this->SetValue('DOD',$d['bat'][9]);
        $this->SetValue('EOD',$d['bat'][10]);
        $this->SetValue('Rules',$device->info($d));
        $this->SetValue('TariffTarget',$d['tou'][4]);
        $this->UpdateFormField('ReadInfo','caption',date('H:i:s').' · '.$device->info($d));
        $this->seasonMessage($message);
    }
}

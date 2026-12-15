<?php

trait SofarPccEditor
{
    private function pccMessage(string $message): void
    {
        $this->SetValue('PccStatus',date('d.m. H:i:s').' · '.$message);
        $this->UpdateFormField('PccInfo','caption',$message);
    }

    private function displayPcc(array $words,?int $gridWatts,bool $form): void
    {
        $reading=SofarDevice::pccReading($words,$gridWatts);
        $this->rememberOverview(['pcc'=>$words,'grid'=>$gridWatts,'meterTime'=>time()]);
        $this->SetValue('PccReading',date('H:i:s').' · '.$reading);
        if ($form) $this->UpdateFormField('PccCurrent','caption',$reading);
    }

    private function pccAction(SofarDevice $device,string $action,$value,?array $pending): void
    {
        $device->stage('Netzbezugsgrenze');
        $allowed=$this->ReadPropertyBoolean('ManualTests');
        if ($action==='PccConfirm') {
            $input=json_decode((string)$value,true);
            $device->check($allowed,'Manuelles Schreiben ist gesperrt');
            $device->check(is_array($input) && ($pending['pcc']??null)===$input && ($pending['until']??0)>=time(),
                'Neue Vorschau für die Netzbezugsgrenze erforderlich');
            $words=$device->confirmPcc($input,$pending['hash'],$pending['until']);
            $message='Gespeichert und zweimal rückgelesen · '.SofarDevice::pccLabel($words);
        } else {
            $d=$device->readPcc();
            $words=$d['pcc'];
            $message='Gelesen · '.SofarDevice::pccLabel($words);
        }
        $grid=null;
        try {
            $grid=(int)round($device->measurements(['Grid'])['Grid']*1000);
        } catch (RuntimeException $e) {
            // A separate meter failure does not invalidate two verified configuration reads.
            if ($action==='PccPreview') throw $e;
            $message.=' · Netzmessung fehlgeschlagen';
        }
        $this->displayPcc($words,$grid,true);
        if ($action==='PccPreview') {
            $input=json_decode((string)$value,true);
            $device->check(is_array($input),'Eingaben prüfen');
            $plan=$device->pccPlan($d,$input);
            $this->pccMessage($plan['label'].($allowed ? ' · 60 Sekunden gültig' : ' · Schreiben gesperrt'));
            if ($allowed) {
                $this->SetBuffer('Pending',json_encode(['pcc'=>$input,'hash'=>$plan['hash'],'until'=>time()+60]));
                $this->UpdateFormField('PccConfirmButton','enabled',true);
            }
            return;
        }
        $this->UpdateFormField('PccEnabled','value',(bool)$words[0]);
        $this->UpdateFormField('PccWatts','value',$words[1]*100);
        $this->pccMessage($message);
    }
}

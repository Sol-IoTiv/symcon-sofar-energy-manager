<?php

/** The form reads cached values only. It never loads a slot or opens a device connection. */
trait SofarOverview
{
    private function overviewState(): array
    {
        return json_decode($this->GetBuffer('OverviewState'),true) ?: [];
    }

    private function rememberOverview(array $changes): void
    {
        $this->SetBuffer('OverviewState',json_encode($changes+$this->overviewState()));
    }

    private function rememberSettings(array $d): void
    {
        $this->rememberOverview(['mode'=>$d['mode'],'reserve'=>100-$d['bat'][9],
            'island'=>100-$d['bat'][10],'rule'=>$d['tou'],'settingsTime'=>time()]);
    }

    private static function formatWatts(int $watts): string
    {
        return number_format($watts,0,',','.').' W';
    }

    private function overviewFields(): array
    {
        $state=$this->overviewState();
        $error=$this->GetBuffer('OverviewError');
        $job=$this->ReadAttributeString('ChargeJob')!=='';
        $summer=$this->ReadPropertyInteger('SummerReserve');
        $winter=$this->ReadPropertyInteger('WinterReserve');
        $manual=$this->ReadPropertyBoolean('ManualTests');
        $season=$manual && $this->ReadPropertyBoolean('SeasonWrite');
        $mode=$state['mode']??null;
        $t=$state['rule']??null;
        $reserve=$state['reserve']??null;
        $island=$state['island']??null;
        $ttl=max(120,2*$this->ReadPropertyInteger('Interval'));
        $fresh=static fn($ts)=>$ts>0 && time()-$ts>=0 && time()-$ts<=$ttl;
        $current=$fresh($state['settingsTime']??0);
        $profile='';
        if (!$job && $mode===0 && $reserve===$summer) $profile='Sommer';
        if (!$job && $mode===1 && $reserve===$winter && $t[0]===0 && $t[1]===1 && $t[4]===$winter) $profile='Winter';
        $title=$mode===null ? 'Gerätestand mit „Jetzt auslesen“ laden' :
            ($profile!=='' ? $profile.' · ' : '').(SofarDevice::MODES[$mode]??'Unbekannter Modus').
            ' · Stand '.date('d.m. H:i:s',$state['settingsTime']).($current?'':' · veraltet');
        if ($job) $title='Einmaliger Auftrag aktiv · '.$title;
        if ($error!=='') $title='Bitte Diagnose prüfen · '.$title;

        $block='';
        if (!$current) $block='Gerätestand aktualisieren';
        elseif ($mode!==0) $block=$mode===1?'Tarifzeit aktiv':'Eigenverbrauch erforderlich';
        elseif ($t[0]!==0) $block='Tarifplatz 0 erforderlich';
        elseif ($t[1]!==0) $block='Regel 0 ist freigegeben';
        elseif ($reserve!==80 || $island!==10) $block='Netzreserve 80 % und Inselreserve 10 % erforderlich';
        $charge=$job?'Auftrag aktiv':($block!==''?'Gesperrt · '.$block:($manual?'Kein Auftrag':'Nur Vorschau'));
        $chargeDetail=$job ? $this->GetValue('GridStatus') : ($block!=='' ?
            $block.'. Für einen Einzelstart müssen Eigenverbrauch aktiv und alle Tarifregeln aus sein.' :
            'Vor dem Start alle anderen Tarifregeln prüfen. Bei Ausfall von Symcon Modus und Regel 0 kontrollieren.');

        $fields=[
            'SetupPanel'=>['caption'=>'Einrichtung & Freigaben · '.($manual?'manuelles Schreiben erlaubt':'nur lesen')],
            'AccessPanel'=>['caption'=>'Schreibfreigaben · Saisonwechsel '.($season?'erlaubt':'gesperrt')],
            'DefaultsPanel'=>['caption'=>"Saisonvorgaben · Sommer $summer % · Winter $winter %"],
            'Overview'=>['caption'=>$title],
            'SeasonPanel'=>['caption'=>'Saison & Reserven'.($mode===null?'':" · Netz $reserve % · Insel $island %")],
            'SeasonDefaults'=>['caption'=>"Sommer $summer % · Winter $winter % · ".($season?'Wechsel freigegeben':'Wechsel gesperrt').
                ' · Vorgaben und Schreibrechte unter „Einrichtung & Freigaben“'],
            'TariffPanel'=>['caption'=>'Tarife'.($t===null?'':' · Platz '.$t[0].($t[1]?' freigegeben':' aus').
                ($t[4]?' · '.$t[4].' % · '.self::formatWatts($t[5]*65536+$t[6]).' Ladeleistung':''))],
            'ChargePanel'=>['caption'=>'Einmalige Netzladung · '.$charge],
            'ChargeState'=>['caption'=>$chargeDetail],
            'ChargeInputs'=>['visible'=>!$job && $block===''],
            'GridStopButton'=>['visible'=>$job],
            'DiagnosticsPanel'=>['caption'=>'Diagnose & Einzeltests'.($error!==''?' · Fehler':'')],
            'ConnectionInfo'=>['caption'=>$error!==''?$error:(string)$this->GetValue('Connection')],
            'SourceInfo'=>['caption'=>(string)$this->GetValue('SourceState')],
            'ReadInfo'=>['caption'=>(string)$this->GetValue('Rules')]
        ];
        foreach (['LastFault','RegisterDiff','WriteTrace','ReadTrace'] as $name) {
            $fields['Diag'.$name]=['caption'=>$this->GetValue($name)?:'Noch kein Eintrag'];
        }
        $hasSample=$fresh($state['sample']??0);
        $missing=$state['missing']??[];
        $soc=$hasSample && !in_array(self::FIELDS['SOC'][0],$missing,true) ? (int)$this->GetValue('SOC') : null;
        if ($soc!==null && ($soc<0 || $soc>100)) $soc=null;
        $battery=$soc===null?'Akkustand nicht aktuell':'Akku '.$soc.' %';
        if ($hasSample && !in_array(self::FIELDS['Battery'][0],$missing,true)) {
            $power=(int)round($this->GetValue('Battery')*1000);
            $battery.=$power===0?' · ruht':($power>0?' · lädt mit ':' · entlädt mit ').self::formatWatts(abs($power));
        }
        if ($current && $mode===1 && $t[1]===1 && $t[4]>0 && $t[4]<=100) {
            $battery.=' · Ziel Tarif '.$t[0].' bei '.$t[4].' %';
        }
        $fields['BatteryInfo']=['caption'=>$battery];
        $fields['BatteryBar']=['current'=>$soc??0,'visible'=>$soc!==null];
        $pcc=$state['pcc']??null;
        $limit=$pcc && $pcc[0] ? $pcc[1]*100 : 0;
        $fields['PccPanel']=['caption'=>'Netzbezugsgrenze · '.($pcc===null?'nicht gelesen':
            ($pcc[0]?self::formatWatts($limit).' am Hausanschluss':'aus'))];
        $grid=$fresh($state['meterTime']??0) ? ($state['grid']??null) : null;
        $import=max(0,-(int)$grid);
        $net=$grid===null?'Netzleistung nicht aktuell':($grid>0?'Einspeisung ':'Netzbezug ').self::formatWatts(abs($grid));
        if ($grid!==null && $limit>0) {
            $net.=' · '.self::formatWatts(abs($limit-$import)).($import>$limit?' über der Grenze':' bis zur Grenze');
        }
        $fields['GridReading']=['caption'=>$net];
        $fields['ImportBar']=['current'=>$limit ? min(100,(int)round(100*$import/$limit)) : 0,
            'visible'=>$grid!==null && $limit>0];
        return $fields;
    }

    public function GetConfigurationForm(): string
    {
        $form=json_decode(file_get_contents(__DIR__.'/form.json'),true,512,JSON_THROW_ON_ERROR);
        $fields=$this->overviewFields();
        // Prefill once on open. A periodic update must never replace a user's draft.
        $state=$this->overviewState();
        if (isset($state['pcc'])) {
            $fields['PccEnabled']=['value'=>(bool)$state['pcc'][0]];
            $fields['PccWatts']=['value'=>$state['pcc'][1]*100];
            $fields['PccCurrent']=['caption'=>'Letzte Messung · '.(string)$this->GetValue('PccReading')];
        }
        if (isset($state['rule']) && in_array($state['rule'][0],[0,1,2,3],true)) {
            $fields['TariffSlot']=['value'=>$state['rule'][0]];
        }
        if ($this->GetBuffer('OverviewError')!=='') {
            $fields['DiagnosticsPanel']['expanded']=true;
            $fields['FaultPanel']['expanded']=true;
        }
        if ($this->ReadPropertyString('Host')==='') {
            $fields['SetupPanel']['expanded']=true;
            $fields['LinkPanel']['expanded']=true;
        }
        $apply=static function(array &$items) use (&$apply,$fields) {
            foreach ($items as &$item) {
                $item=($fields[$item['name']??'']??[])+$item;
                if (isset($item['items'])) $apply($item['items']);
            }
        };
        $apply($form['elements']);
        $apply($form['actions']);
        return json_encode($form,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function refreshOverview(string $action,string $fault,bool $attempted): void
    {
        $previous=$this->GetBuffer('OverviewError');
        if ($fault!=='' && $attempted) $this->SetBuffer('OverviewState','');
        $this->SetBuffer('OverviewError',$fault);
        $fields=$this->overviewFields();
        if ($fault!=='' && $fault!==$previous) {
            $fields['DiagnosticsPanel']['expanded']=true;
            $fields['FaultPanel']['expanded']=true;
        }
        if ($fault!=='' || !$fields['ChargeInputs']['visible']) {
            $fields['GridStartButton']=['enabled'=>false,'visible'=>false];
        }
        if ($fault!=='') {
            foreach (['TariffConfirmButton','PccConfirmButton','SeasonConfirmButton'] as $name) {
                $fields[$name]=['enabled'=>false];
            }
        }
        if ($action==='Poll' && !$attempted && $fault==='') {
            // Periodic reads never replace drafts or touch preview and confirmation fields.
            unset($fields['DiagWriteTrace'],$fields['DiagReadTrace'],$fields['DiagLastFault'],$fields['DiagRegisterDiff']);
        }
        foreach ($fields as $name=>$properties) {
            foreach ($properties as $key=>$value) $this->UpdateFormField($name,$key,$value);
        }
    }
}

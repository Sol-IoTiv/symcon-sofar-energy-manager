<?php

require_once __DIR__.'/SofarDevice.php';
require_once __DIR__.'/TariffEditor.php';
require_once __DIR__.'/PccEditor.php';
require_once __DIR__.'/SeasonEditor.php';
require_once __DIR__.'/Overview.php';

class SofarEnergyManager extends IPSModule
{
    use SofarTariffEditor;
    use SofarPccEditor;
    use SofarSeasonEditor;
    use SofarOverview;

    // Name, profile, integer (otherwise float). Sources are never written to.
    private const FIELDS = [
        'PV' => ['PV gesamt', '~Power', false],
        'Grid' => ['Netz (Bezug negativ)', '~Power', false],
        'House' => ['Hausverbrauch direkt', '~Power', false],
        'Battery' => ['Speicherleistung', '~Power', false],
        'SOC' => ['Ladezustand', '~Intensity.100', true],
        'SOH' => ['Gesundheit', '~Intensity.100', true],
        'Voltage' => ['Batteriespannung', 'SFEM.V', false],
        'Current' => ['Batteriestrom', 'SFEM.A', false],
        'Temperature' => ['Speichertemperatur', 'SFEM.Temp', false],
        'Cycles' => ['Ladezyklen', '', true],
        'State' => ['Wechselrichterstatus', '', true],
        'PVToday' => ['PV heute', '~Electricity', false],
        'HouseToday' => ['Verbrauch heute', '~Electricity', false],
        'ImportToday' => ['Bezug heute', '~Electricity', false],
        'ExportToday' => ['Einspeisung heute', '~Electricity', false],
    ];

    public function Create()
    {
        parent::Create();
        $this->RegisterAttributeString('ChargeJob','');
        $this->RegisterPropertyString('Host','');
        $this->RegisterPropertyInteger('Port',502);
        $this->RegisterPropertyInteger('Unit',1);
        $this->RegisterPropertyInteger('Interval',60);
        $this->RegisterPropertyBoolean('ManualTests',false);
        $this->RegisterPropertyBoolean('SeasonWrite',false);
        $this->RegisterPropertyInteger('SummerReserve',20);
        $this->RegisterPropertyInteger('WinterReserve',80);
        foreach (self::FIELDS as $key=>$field) {
            $this->RegisterPropertyInteger('Source'.$key,0);
        }
        $this->RegisterTimer('ConfigRead',0,'IPS_RequestAction('.$this->InstanceID.', "Poll", 0);');
    }

    private function setupFields(): void
    {
        foreach (['V'=>[' V',1], 'A'=>[' A',2], 'Temp'=>[' °C',1]] as $key=>[$suffix,$digits]) {
            $profile = 'SFEM.'.$key;
            if (!IPS_VariableProfileExists($profile)) {
                IPS_CreateVariableProfile($profile,2);
                IPS_SetVariableProfileText($profile,'',$suffix);
                IPS_SetVariableProfileDigits($profile,$digits);
            }
        }
        $this->RegisterVariableString('Connection','Letzte Geräteabfrage','',1);
        $this->RegisterVariableInteger('LastRead','Letzte erfolgreiche Abfrage','~UnixTimestamp',2);
        $this->RegisterVariableString('SourceState','Messquellen bei der letzten Prüfung','',3);
        $this->RegisterVariableString('Result','Letzter Schreibtest','',4);
        $this->RegisterVariableString('GridStatus','Einmalige Netzladung','',5);
        if ($this->GetValue('GridStatus')==='') $this->SetValue('GridStatus','Kein Auftrag');
        $this->RegisterVariableString('WriteTrace','Modbus · Schreibprotokoll','',6);
        $this->RegisterVariableString('LastFault','Modbus · Letzter Fehler','',7);
        $this->RegisterVariableString('ReadTrace','Modbus · Letzte manuelle Abfrage','',8);
        $this->RegisterVariableString('RegisterDiff','Modbus · Registerabweichungen','',9);
        if ($this->GetValue('RegisterDiff')==='') $this->SetValue('RegisterDiff','Noch keine Abweichung erfasst');
        $position = 10;
        foreach (self::FIELDS as $key=>[$label,$profile,$integer]) {
            if ($integer) $this->RegisterVariableInteger($key,$label,$profile,$position++);
            else $this->RegisterVariableFloat($key,$label,$profile,$position++);
        }
        $this->RegisterVariableString('Mode','Betriebsart','',30);
        $this->RegisterVariableInteger('DOD','Entladetiefe Netz (DOD)','~Intensity.100',31);
        $this->RegisterVariableInteger('EOD','Entladetiefe Insel (EOD)','~Intensity.100',32);
        $this->RegisterVariableInteger('TariffTarget','SOC-Ziel der ausgelesenen Tarifregel','~Intensity.100',33);
        $this->RegisterVariableString('Rules','Ausgewählte Zeit- und Tarifregel','',34);
        $this->RegisterVariableString('Peak','Spitzenkappung · hinterlegte Grenzwerte','',35);
        $this->RegisterVariableString('TariffStatus','Tarifverwaltung · letzte Aktion','',36);
        $this->RegisterVariableString('PccReading','Netzbezugsgrenze · Messung und Spielraum','',37);
        $this->RegisterVariableString('PccStatus','Netzbezugsgrenze · letzte Aktion','',38);
        $this->RegisterVariableString('SeasonStatus','Saison · letzte Aktion','',39);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetBuffer('OverviewState','');
        $this->SetBuffer('OverviewError','');
        $this->SetBuffer('TariffLoaded','');
        $this->SetTimerInterval('ConfigRead',$this->ReadAttributeString('ChargeJob')!=='' ? 60000 : 0);
        $this->SetBuffer('Pending','');
        $this->setupFields();
        foreach ($this->sources() as $id=>$key) {
            $this->UnregisterMessage($id,VM_UPDATE);
            $this->UnregisterReference($id);
        }
        $map = [];
        foreach (self::FIELDS as $key=>$field) {
            $id = $this->ReadPropertyInteger('Source'.$key);
            if (!$id) continue;
            if (!IPS_VariableExists($id) || IPS_GetParent($id)===$this->InstanceID || isset($map[$id])
                || !in_array(IPS_GetVariable($id)['VariableType'],[1,2],true)) {
                $this->SetBuffer('Sources','');
                $this->SetValue('Connection','Ungültige oder doppelte Quelle für '.$field[0]);
                $this->SetStatus(202);
                return;
            }
            $map[$id] = $key;
        }
        $this->SetBuffer('Sources',json_encode($map));
        foreach ($map as $id=>$key) {
            $this->RegisterReference($id);
            $this->RegisterMessage($id,VM_UPDATE);
            $this->mirror($id,$key);
        }
        $host = $this->ReadPropertyString('Host');
        $interval = $this->ReadPropertyInteger('Interval');
        if (!$host) {
            $this->SetStatus(104);
            return;
        }
        if (!filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) || $interval<0 || $interval>3600) {
            $this->SetStatus(202);
            return;
        }
        $this->schedule($this->ReadAttributeString('ChargeJob')!=='');
        $this->SetValue('Connection','Bereit für Abfrage');
        $this->SetStatus(102);
    }

    private function sources(): array
    {
        return json_decode($this->GetBuffer('Sources'),true) ?: [];
    }

    private function mirror(int $id,string $key): bool
    {
        if (!IPS_VariableExists($id)) return false;
        $age = time()-IPS_GetVariable($id)['VariableUpdated'];
        if ($age<0 || $age>120) return false;
        $value = GetValue($id);
        if (!is_numeric($value) || !is_finite((float)$value)) return false;
        if (in_array($key,['SOC','SOH'],true) && ($value<0 || $value>100)) return false;
        $this->SetValue($key,self::FIELDS[$key][2] ? (int)$value : (float)$value);
        return true;
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message !== VM_UPDATE) return;
        $key = $this->sources()[$SenderID] ?? null;
        if ($key !== null) $this->mirror($SenderID,$key);
    }

    private function record(SofarDevice $device,array $d): void
    {
        $map = $this->sources();
        $missing = array_diff(array_keys(self::FIELDS),array_values($map));
        $values = $device->measurements($missing);
        $info = $device->info($d);
        $stale = [];
        foreach ($map as $id=>$key) {
            if (!$this->mirror($id,$key)) $stale[] = self::FIELDS[$key][0];
        }
        foreach ($values as $key=>$value) {
            $this->SetValue($key,self::FIELDS[$key][2] ? (int)$value : (float)$value);
        }
        $this->SetValue('SourceState',$stale ? 'Fehlend oder veraltet · '.implode(', ',$stale) :
            count($map).' über Symcon · '.count($values).' direkt');
        $this->SetValue('Mode',SofarDevice::MODES[$d['mode']] ?? 'Unbekannt ('.$d['mode'].')');
        $this->SetValue('DOD',$d['bat'][9]);
        $this->SetValue('EOD',$d['bat'][10]);
        $this->SetValue('TariffTarget',$d['tou'][4]);
        $this->SetValue('Rules',$info);
        $this->SetValue('Peak','Bezug '.$device->watts($d['peak'],0).' W · Abgabe '.$device->watts($d['peak'],2).' W');
        $this->rememberSettings($d);
        $this->rememberOverview(['sample'=>time(),'missing'=>$stale,'pcc'=>null,'grid'=>null]);
        // Optional telemetry only. A missing PCC register must not block other functions.
        try {
            $words=$device->pccWords();
            $grid=in_array(self::FIELDS['Grid'][0],$stale,true) ? null : (int)round($this->GetValue('Grid')*1000);
            $this->displayPcc($words,$grid,false);
        } catch (RuntimeException $e) {
            $this->SetValue('PccReading',date('H:i:s').' · PCC-Abfrage fehlgeschlagen · '.$e->getMessage());
        }
        $this->SetValue('Connection','SP2 · V121202 · Protokoll 1.24 · gelesen');
        $this->SetValue('LastRead',time());
        $this->SetStatus(102);
    }

    private function schedule(bool $active): void
    {
        $interval = $this->ReadPropertyInteger('Interval');
        $seconds = $interval===0 ? 0 : max(10,$interval);
        if ($active) $seconds = min(60,$seconds ?: 60);
        $this->SetTimerInterval('ConfigRead',$seconds*1000);
    }

    private function saveCharge(array $job): void
    {
        $encoded=$job ? json_encode($job,JSON_THROW_ON_ERROR) : '';
        $this->WriteAttributeString('ChargeJob',$encoded);
        if ($this->ReadAttributeString('ChargeJob')!==$encoded) throw new RuntimeException('Auftrag nicht gespeichert');
        $this->schedule((bool)$job);
    }

    private function gridAction(SofarDevice $device, string $action, $value, $pending, array $job): void
    {
        $save = function(array $data) { $this->saveCharge($data); };
        if ($action==='GridPreview' || $action==='GridStart') {
            $args = json_decode((string)$value);
            $device->check(!$job,'Ladeauftrag bereits aktiv');
            $device->check(is_array($args) && count($args)===($action==='GridStart' ? 3 : 2)
                && is_int($args[0]) && is_int($args[1]),'Ladeleistung und Ladeziel als ganze Zahlen eingeben');
            [$watts,$target]=$args;
        }
        if ($action==='GridPreview') {
            $plan = $device->gridPlan($device->snapshot(),$watts,$target);
            $msg = $plan['label'];
            $this->SetValue('GridStatus','Nur Vorschau · '.$msg.' · kein Start');
            if ($this->ReadPropertyBoolean('ManualTests')) {
                $this->SetBuffer('Pending',json_encode(['grid'=>[$watts,$target],'hash'=>$plan['hash'],
                    'until'=>time()+60]));
                $this->UpdateFormField('GridStartButton','enabled',true);
                $this->UpdateFormField('GridStartButton','visible',true);
                $msg.=' · Start innerhalb von 60 Sekunden bestätigen';
            } else $msg.=' · Nur Vorschau, manuelle Tests gesperrt';
            $this->UpdateFormField('GridInfo','caption',$msg);
            return;
        }
        if ($action==='GridStart') {
            $device->check($this->ReadPropertyBoolean('ManualTests'),'Start gesperrt');
            $device->check(($pending['grid']??null)===[$watts,$target] && ($pending['until']??0)>=time(),
                'Vorschau fehlt, abgelaufen oder Eingaben geändert. Bitte erneut prüfen.');
            $device->check($args[2]===true,'Zuerst weitere Tarifregeln prüfen');
            $msg = $device->startGrid($watts,$target,$pending['hash'],$pending['until'],$save);
        } else {
            $device->check($job && in_array($action,['Poll','GridStop'],true),'Kein aktiver Ladeauftrag');
            $msg = $device->watchGrid($job,$action==='GridStop',$save);
        }
        $this->SetValue('GridStatus',date('d.m. H:i:s').' · '.$msg);
        if ($action!=='Poll' || $this->ReadAttributeString('ChargeJob')==='') {
            $this->LogMessage($msg,KL_MESSAGE);
            $this->UpdateFormField('GridInfo','caption',$msg);
        }
    }

    private function recordTrace(SofarDevice $device, string $action, string $fault): void
    {
        $write = $device->attemptedWrite() || in_array($action,['GridStart','GridStop','Confirm','TariffConfirm','PccConfirm','SeasonConfirm'],true);
        if (!$write && $action==='Poll' && $fault==='') return;
        $names=['GridStart'=>'Netzladung starten','GridStop'=>'Netzladung stoppen',
            'Poll'=>'Überwachung','Read'=>'Auslesen','Confirm'=>'Einzeltest',
            'Preview'=>'Vorschau Einzeltest','GridPreview'=>'Vorschau Netzladung',
            'PccRead'=>'Netzbezugsgrenze lesen','PccPreview'=>'Vorschau Netzbezugsgrenze',
            'PccConfirm'=>'Netzbezugsgrenze speichern',
            'SeasonRead'=>'Saison lesen','SeasonPreview'=>'Saisonvorschau','SeasonConfirm'=>'Saisonwechsel',
            'TariffRead'=>'Tarif lesen','TariffSelect'=>'Tarifplatz wählen',
            'TariffPreview'=>'Tarifvorschau','TariffConfirm'=>'Tarifaktion'];
        $line=date('d.m.Y H:i:s').' · '.$names[$action].' · '.
            ($fault==='' ? 'OK' : 'Fehler · '.$fault).' | '.$device->report();
        if ($fault!=='') $this->SetValue('LastFault',$line);
        $detail=$device->registerMismatch();
        if ($fault!=='' && $detail!=='') {
            $history=$this->GetValue('RegisterDiff');
            $entries=$history==='Noch keine Abweichung erfasst' ? [] : explode("\n\n",$history);
            array_unshift($entries,date('d.m.Y H:i:s').' · '.$names[$action]."\n".$detail);
            $this->SetValue('RegisterDiff',implode("\n\n",array_slice($entries,0,4)));
        }
        if ($write) {
            // Retain a failed start even when a later recovery writes successfully.
            $history=explode("\n",$this->GetValue('WriteTrace'));
            array_unshift($history,$line);
            $this->SetValue('WriteTrace',implode("\n",array_slice(array_filter($history),0,4)));
        } elseif ($action!=='Poll') {
            $this->SetValue('ReadTrace',$line);
        }
    }

    public function RequestAction($Ident, $Value)
    {
        $tariff=in_array($Ident,['TariffRead','TariffSelect','TariffPreview','TariffConfirm'],true);
        $pcc=in_array($Ident,['PccRead','PccPreview','PccConfirm'],true);
        $season=in_array($Ident,['SeasonRead','SeasonPreview','SeasonConfirm'],true);
        if (!$season && !$pcc && !$tariff && !in_array($Ident,['Poll','Read','Preview','Confirm','GridPreview','GridStart','GridStop'],true)) throw new InvalidArgumentException('Unbekannte Aktion');
        $lock = 'SFEM.'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock,1000)) {
            if ($Ident !== 'Poll') echo 'Geräteabfrage läuft. Bitte erneut versuchen.';
            return;
        }
        $device = new SofarDevice();
        $reading = false;
        $fault = '';
        $grid = strpos($Ident,'Grid')===0;
        try {
            $saved = $this->ReadAttributeString('ChargeJob');
            $job = $saved==='' ? [] : json_decode($saved,true,512,JSON_THROW_ON_ERROR);
            $grid = $grid || ($job && $Ident==='Poll');
            $device->check(!$job || in_array($Ident,['Read','Poll','GridStop','PccRead','SeasonRead'],true),'Zuerst Netzladung beenden');
            $pending = json_decode($this->GetBuffer('Pending'),true);
            if ($Ident !== 'Poll') {
                $this->SetBuffer('Pending','');
                $this->UpdateFormField('GridStartButton','enabled',false);
                $this->UpdateFormField('GridStartButton','visible',false);
                $this->UpdateFormField('TariffConfirmButton','enabled',false);
                $this->UpdateFormField('PccConfirmButton','enabled',false);
                $this->UpdateFormField('SeasonConfirmButton','enabled',false);
            }
            if ($Ident === 'Confirm') {
                $device->check($this->ReadPropertyBoolean('ManualTests'),'Schreibtests sind gesperrt');
                $args = json_decode((string)$Value,true);
                $device->check(is_array($pending) && isset($pending['input']) && ($pending['until']??0)>=time() &&
                    ($args[0]??null)===$pending['input'] && is_string($args[1]??null) &&
                    hash_equals($pending['code'],$args[1]),'Code, Eingabe oder Frist ungültig. Neue Vorschau erforderlich.');
            }
            $reading = true;
            $device->connect($this->ReadPropertyString('Host'),$this->ReadPropertyInteger('Port'),$this->ReadPropertyInteger('Unit'));
            if ($season) {
                $reading=false;
                $this->seasonAction($device,$Ident,$Value,$pending);
                return;
            }
            if ($pcc) {
                $reading=false;
                $this->pccAction($device,$Ident,$Value,$pending);
                return;
            }
            if ($tariff) {
                $reading=false;
                $this->tariffAction($device,$Ident,$Value,$pending);
                return;
            }
            if ($grid) {
                $reading = false;
                $this->gridAction($device,$Ident,$Value,$pending,$job);
                if ($Ident==='GridPreview') return;
                $reading = true;
            }
            if ($Ident === 'Confirm') {
                $reading = false;
                $result = $device->confirm($pending['input'],$pending['hash'],$pending['until']);
                $this->SetValue('Result',date('d.m.Y H:i:s').' · '.$result);
                $this->LogMessage($result,KL_MESSAGE);
                $this->UpdateFormField('PreviewInfo','caption',$result);
                $this->UpdateFormField('ConfirmCode','value','');
                $reading = true;
            }
            $device->stage($device->attemptedWrite() ? 'Abschließende Geräteabfrage' : 'Geräteabfrage');
            $d = $device->snapshot();
            $this->record($device,$d);
            $reading = false;
            if ($Ident === 'Poll') return;
            $this->UpdateFormField('ReadInfo','caption',date('H:i:s').' · '.$device->info($d));
            if ($Ident === 'Preview') {
                $input = json_decode((string)$Value,true);
                $device->check(is_array($input),'Eingaben fehlen');
                $plan = $device->plan($d,$input);
                $label = $plan['label'];
                if ($this->ReadPropertyBoolean('ManualTests')) {
                    $code = (string)random_int(100000,999999);
                    $this->SetBuffer('Pending',json_encode(['hash'=>$plan['hash'],'input'=>$input,'code'=>$code,'until'=>time()+60]));
                    $label .= ' · Bestätigungscode '.$code.' · 60 Sekunden';
                } else {
                    $label .= ' · Nur Vorschau';
                }
                $this->UpdateFormField('ConfirmCode','value','');
                $this->UpdateFormField('PreviewInfo','caption',$label);
            } elseif ($Ident === 'Read') {
                $this->UpdateFormField('PreviewInfo','caption','Für einen Test neue Vorschau anfordern.');
            }
        } catch (Throwable $e) {
            $this->SetBuffer('Pending','');
            $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Interner Fehler · '.get_class($e);
            $fault = $msg;
            if ($reading) {
                $this->SetBuffer('OverviewState','');
                $this->SetValue('Connection','Abfrage fehlgeschlagen · '.$msg);
                $this->SetStatus(201);
            }
            if ($season) {
                if ($device->attemptedWrite()) {
                    $this->SetBuffer('TariffLoaded','');
                    $this->UpdateFormField('TariffEditor','visible',false);
                    $msg='Teiländerung möglich. Am Gerät prüfen. Kein automatischer Rücksprung. · '.$msg;
                }
                $this->UpdateFormField('SeasonConfirmButton','enabled',false);
                $this->seasonMessage($msg);
                return;
            }
            if ($pcc) {
                if ($device->attemptedWrite()) $msg='Am Gerät prüfen · keine Wiederholung · '.$msg;
                $this->UpdateFormField('PccConfirmButton','enabled',false);
                $this->pccMessage($msg);
                return;
            }
            if ($tariff) {
                if ($device->attemptedWrite() || in_array($Ident,['TariffRead','TariffSelect'],true)) {
                    $this->SetBuffer('TariffLoaded','');
                    $this->UpdateFormField('TariffEditor','visible',false);
                }
                if ($device->attemptedWrite()) $msg='Am Gerät prüfen · keine Wiederholung · '.$msg;
                $this->UpdateFormField('TariffConfirmButton','enabled',false);
                $this->tariffMessage($msg);
                return;
            }
            if ($grid) {
                if ($Ident==='GridPreview' && empty($job)) {
                    $this->SetValue('GridStatus','Vorschau nicht möglich · '.$msg);
                } elseif ($Ident!=='GridPreview') {
                    $this->SetValue('GridStatus',date('d.m. H:i:s').' · Prüfen · '.$msg);
                    $this->LogMessage('Netzladung · '.$msg,KL_WARNING);
                }
                $this->UpdateFormField('GridInfo','caption',$msg);
                return;
            }
            if ($Ident === 'Confirm') {
                $msg = 'Test prüfen · keine automatische Wiederholung · '.$msg;
                $this->SetValue('Result',date('d.m.Y H:i:s').' · '.$msg);
                $this->LogMessage($msg,KL_WARNING);
            }
            if ($Ident !== 'Poll') $this->UpdateFormField('PreviewInfo','caption',$msg);
        } finally {
            $device->close();
            try {
                $this->recordTrace($device,$Ident,$fault);
            } catch (Throwable $e) {
                $this->LogMessage('Modbus-Diagnose konnte nicht gespeichert werden',KL_WARNING);
            }
            try {
                $this->refreshOverview($Ident,$fault,$device->attemptedWrite());
            } catch (Throwable $e) {
                $this->LogMessage('Formularübersicht konnte nicht aktualisiert werden · '.$e->getMessage(),KL_WARNING);
            } finally {
                IPS_SemaphoreLeave($lock);
            }
        }
    }
}

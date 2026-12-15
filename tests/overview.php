<?php
// Console-free regression checks. No transport is installed in this fixture.
class IPSModule {
    public $values=[], $buffers=[], $updates=[], $job='', $host='configured';
    function GetValue($key){return $this->values[$key]??'';}
    function SetValue($key,$value){$this->values[$key]=$value;}
    function GetBuffer($key){return $this->buffers[$key]??'';}
    function SetBuffer($key,$value){$this->buffers[$key]=$value;}
    function ReadPropertyString($key){return $this->host;}
    function ReadPropertyInteger($key){return ['Interval'=>60,'SummerReserve'=>20,'WinterReserve'=>80][$key];}
    function ReadPropertyBoolean($key){return $key==='ManualTests';}
    function ReadAttributeString($key){return $this->job;}
    function UpdateFormField($key,$param,$value){$this->updates[$key][$param]=$value;}
}
require __DIR__.'/../SofarEnergyManager/module.php';
function verify($condition,$name){
    if (!$condition) throw new Exception($name);
}
function flattenFields(array $list,array &$out){
    foreach ($list as $item) {
        if (isset($item['name'])) {
            verify(!isset($out[$item['name']]),'Duplicate '.$item['name']);
            $out[$item['name']]=$item;
        }
        if (isset($item['items'])) flattenFields($item['items'],$out);
    }
}
$m=new SofarEnergyManager();
$fields=function()use($m){
    $form=json_decode($m->GetConfigurationForm(),true,512,JSON_THROW_ON_ERROR);
    $out=[];
    flattenFields(array_merge($form['elements'],$form['actions']),$out);
    return $out;
};
$update=Closure::bind(function($key,$arg){$this->refreshOverview($key,$arg,false);},$m,SofarEnergyManager::class);
$m->host='';
$f=$fields();
verify($f['SetupPanel']['expanded'] && $f['LinkPanel']['expanded'],'New setup');
verify(!$f['BatteryBar']['visible'] && !$f['ChargeInputs']['visible'],'Unknown state');
verify(!$f['TariffEditor']['visible'] && !$f['GridStartButton']['visible'],'No implicit draft or start');
foreach (['SeasonConfirmButton','PccConfirmButton','GridStartButton','TariffConfirmButton'] as $name) {
    verify(!$f[$name]['enabled'] && isset($f[$name]['confirm']),'Confirmation '.$name);
}
$m->host='configured';
$m->values=['SOC'=>54,'Battery'=>3.11,'LastFault'=>'Historical only'];
$state=['mode'=>1,'reserve'=>80,'island'=>10,'settingsTime'=>time(),'rule'=>[0,1,0,5947,80,0,5000],
    'pcc'=>[1,50],'grid'=>-4940,'sample'=>time(),'meterTime'=>time()];
$set=function()use($m,&$state){$m->SetBuffer('OverviewState',json_encode($state));};
$set();
$f=$fields();
verify(str_contains($f['Overview']['caption'],'Winter') && !isset($f['DiagnosticsPanel']['expanded']),'Winter, old fault stays closed');
verify($f['BatteryBar']['current']===54 && str_contains($f['BatteryInfo']['caption'],'3.110 W'),'Battery');
verify($f['PccEnabled']['value'] && $f['PccWatts']['value']===5000,'Initial PCC values');
verify(str_contains($f['BatteryInfo']['caption'],'Ziel Tarif 0 bei 80 %'),'Target of selected rule');
verify(str_contains($f['GridReading']['caption'],'60 W bis') && $f['ImportBar']['current']===99,'PCC margin');
verify(!$f['ChargeInputs']['visible'] && !$f['GridStopButton']['visible'],'Persistent tariff is not a job');
verify(str_contains($f['SeasonDefaults']['caption'],'gesperrt'),'Independent permission');
$m->job='active';
$f=$fields();
verify($f['GridStopButton']['visible'] && !str_contains($f['Overview']['caption'],'Winter'),'Active job overrides profile');
$update('Poll','Test fault');
verify($m->updates['DiagnosticsPanel']['expanded'] && $m->updates['FaultPanel']['expanded'],'Expand new error');
verify($fields()['GridStopButton']['visible'],'Stop remains reachable on fault');
$m->updates=[];
$update('Poll','Test fault');
verify(!isset($m->updates['DiagnosticsPanel']['expanded']),'Do not repeatedly reopen same fault');
$m->job='';
$state['mode']=0;
$state['rule'][1]=0;
$state['grid']=-5300;
$set();
$update('Read','');
$f=$fields();
verify($f['ChargeInputs']['visible'] && !$f['GridStopButton']['visible'],'Ready for preview');
verify(str_contains($f['GridReading']['caption'],'300 W über') && $f['ImportBar']['current']===100,'PCC overrun');
$state['grid']=850;
$state['reserve']=20;
$set();
$f=$fields();
verify(str_contains($f['Overview']['caption'],'Sommer') && !$f['ChargeInputs']['visible'],'Summer lock');
verify(str_contains($f['GridReading']['caption'],'Einspeisung') && $f['ImportBar']['current']===0,'Export');
$state['missing']=['Ladezustand','Speicherleistung'];
$state['grid']=null;
$set();
$f=$fields();
verify(!$f['BatteryBar']['visible'] && !$f['ImportBar']['visible'],'Stale sources');
$state['settingsTime']-=900;
$state['reserve']=80;
$set();
verify(!$fields()['ChargeInputs']['visible'],'Expired snapshot');
$m->SetBuffer('Pending','preserved');
$m->updates=[];
$update('Poll','');
verify($m->GetBuffer('Pending')==='preserved','No ticket consumption');
foreach ($m->updates as $name=>$params) {
    verify(isset($f[$name]) && !isset($params['value']),'No draft overwrite '.$name);
}
echo "Overview and controls OK\n";

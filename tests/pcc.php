<?php
// Synthetic SP2 only. The IPS stub and Modbus stream come from the grid suite.
require __DIR__.'/grid.php';
$dev=new SofarDevice();
(new ReflectionProperty($dev,'sock'))->setValue($dev,fopen('fixture://fake','r+'));
Fixture::$writes=[];
$editor=new SofarEnergyManager();
$invoke=new ReflectionMethod($editor,'pccAction');
if (PHP_VERSION_ID < 80100) $invoke->setAccessible(true);
$run=function($action,$input=null) use ($dev,$editor,$invoke) {
    $ticket=json_decode($editor->GetBuffer('Pending'),true);
    $editor->SetBuffer('Pending','');
    $invoke->invoke($editor,$dev,'Pcc'.$action,json_encode($input),$ticket);
};
seed(0x1060,[1]);
seed(0x106A,[0,0]);
seed(0x0488,[65536-380]);
$on=[true,5000];
$run('Read');
ok(!$editor->fields['PccEnabled'] && $editor->fields['PccWatts']===0 &&
    str_contains($editor->fields['PccCurrent'],'Bezug 3800 W'),'Read disabled and grid sign');
reject(fn()=>$run('Preview',[false,5000]),'Keine Änderung');
foreach ([0,-100,5050,6553600] as $n) reject(fn()=>$run('Preview',[true,$n]),'100-W-Schritten');
reject(fn()=>$run('Preview',[1,5000]),'ganze Watt');
seed(0x1060,[0]);
reject(fn()=>$run('Preview',$on),'Zähler');
seed(0x1060,[1]);
$editor->enabled=false;
$run('Preview',$on);
ok(!$editor->GetBuffer('Pending'),'No ticket while locked');
reject(fn()=>$run('Confirm',$on),'gesperrt');
$editor->enabled=true;
$run('Preview',$on);
reject(fn()=>$run('Confirm',[true,5100]),'Neue Vorschau');
$run('Preview',$on);
$ticket=json_decode($editor->GetBuffer('Pending'),true);
reject(fn()=>$dev->confirmPcc($on,$ticket['hash'],time()-1),'abgelaufen');
seed(0x106B,[10]);
reject(fn()=>$run('Confirm',$on),'geändert');
seed(0x106B,[0]);
$run('Preview',$on);
seed(0x0404,[4]);
reject(fn()=>$run('Confirm',$on),'Netzbetrieb');
seed(0x0404,[2]);
$run('Preview',$on);
ok(Fixture::$writes===[],'Read, preview, locks and changed settings do not write');
$run('Confirm',$on);
ok(Fixture::$writes===[[0x106A,[1,50]]] && $dev->snapshot()===$initial &&
    str_contains($dev->report(),'zweimal bestätigt'),'5000 W encoded as two words, configuration preserved');
ok(str_contains($editor->fields['PccCurrent'],'1200 W'),'Remaining import capacity');
ok(str_contains(SofarDevice::pccReading([1,50],2000),'5000 W') &&
    str_contains(SofarDevice::pccReading([1,50],2000),'Einspeisung 2000 W') &&
    str_contains(SofarDevice::pccReading([1,50],-6500),'1500 W über') &&
    str_contains(SofarDevice::pccReading([1,50],null),'nicht aktuell'),'Export, excess and stale data');
reject(fn()=>$run('Confirm',$on),'Neue Vorschau');
reject(fn()=>$run('Preview',$on),'Keine Änderung');
seed(0x1110,[1]);
$run('Preview',[false,0]);
$run('Confirm',[false,0]);
ok(Fixture::$writes[1]===[0x106A,[0,50]] && $dev->snapshot()['mode']===1,'Disable keeps watts and tariff mode');
$run('Preview',$on);
Fixture::$modify=static function($q,$reply){
    if ($q['fc']===16) seed(0x106B,[31]);
    return $reply;
};
reject(fn()=>$run('Confirm',$on),'Unerwarteter PCC-Wert');
ok(count(Fixture::$writes)===3 && str_contains($dev->registerMismatch(),'0x106B'),'Conflict traced without retry');
$dev->close();

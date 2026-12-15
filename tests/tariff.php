<?php
// Includes grid and protocol tests with their local synthetic register bank.
require __DIR__.'/grid.php';
$dev=new SofarDevice();
(new ReflectionProperty($dev,'sock'))->setValue($dev,fopen('fixture://fake','r+'));
Fixture::$writes=[];
$editor=new SofarEnergyManager();
$invoke=new ReflectionMethod($editor,'tariffAction');
if (PHP_VERSION_ID < 80100) $invoke->setAccessible(true);
$run=function($action,$value=0) use ($dev,$editor,$invoke) {
    $pending=json_decode($editor->GetBuffer('Pending'),true);
    $editor->SetBuffer('Pending','');
    $invoke->invoke($editor,$dev,'Tariff'.$action,$value,$pending);
};
$json=fn($input)=>json_encode([$editor->fields['TariffSource'],$input]);
$preview=fn($input)=>$run('Preview',$json($input));
$confirm=fn($input)=>$run('Confirm',$json($input));
$run('Read');
ok($editor->fields['TariffSlot']===0 && $editor->fields['TariffWatts']===1000,'Load selected rule');
$run('Select',0);
reject(fn()=>$run('Select',4),'0–3');
$editor->enabled=false;
reject(fn()=>$run('Select',2),'gesperrt');
$editor->enabled=true;
reject(fn()=>$preview([0,...$dev->tariffFields($initial['tou'])]),'Keine Änderung');
$input=[0,0,true,'00:00','23:59',80,5000,'01.11.','31.03.',true,false,false,false,false,false,true];
foreach ([[3,'24:00','Uhrzeit'],[4,'00:00','Beginn'],[5,29,'Ladeziel'],[6,5001,'Ladeleistung'],
    [7,'31.02.','Datum'],[1,3,'zuerst']] as [$idx,$val,$err]) {
    reject(fn()=>$preview(array_replace($input,[$idx=>$val])),$err);
}
reject(fn()=>$preview(array_replace($input,[9=>false,15=>false])),'Wochentag');
$editor->enabled=false;
$preview($input);
ok(!$editor->GetBuffer('Pending'),'No approval while locked');
reject(fn()=>$confirm($input),'gesperrt');
$editor->enabled=true;
$preview($input);
reject(fn()=>$confirm(array_replace($input,[5=>79])),'Neue Tarifvorschau');
$preview($input);
seed(0x1124,[95]);
reject(fn()=>$confirm($input),'geändert');
reject(fn()=>$preview($input),'geändert');
seed(0x1124,[98]);
$preview($input);
$expired=json_decode($editor->GetBuffer('Pending'),true);
$expired['until']=time()-1;
$editor->SetBuffer('Pending',json_encode($expired));
reject(fn()=>$confirm($input),'Neue Tarifvorschau');
ok(!Fixture::$writes,'Reading, preview, same slot and rejected actions never write');

Fixture::$modify=static function($q,$reply){
    if ($q['fc']===16 && $q['a']===0x1120 && $q['n']===1) seed(0x1121,array_fill(0,15,0));
    return $reply;
};
$run('Select',3);
ok(Fixture::$writes===[[0x1120,[3]]] && str_contains($editor->variables['TariffStatus'],'Leerer Platz'),
    'One selector word without commit');
$input[1]=3;
$preview($input);
$confirm($input);
$desired=[3,1,0,23*256+59,80,0,5000,11*256+1,3*256+31,65,0,0,0,0,0,0];
ok(Fixture::$writes[1]===[0x1120,array_replace($desired,[15=>1])] && $dev->readTariff()['tou']===$desired
    && $editor->variables['Mode']==='Eigenverbrauch','Winter rule, Monday and Sunday, verified save without activation');
reject(fn()=>$confirm($input),'Neue Tarifvorschau');
reject(fn()=>$preview($input),'Keine Änderung');
$input[0]=1;
reject(fn()=>$preview(array_replace($input,[5=>70])),'gespeicherte');
seed(0x042C,array_map('intval',explode(' ',date('y n j G i s'))));
$preview($input);
$confirm($input);
reject(fn()=>$preview(array_replace($input,[0=>0,2=>false])),'Eigenverbrauch');
$input[0]=2;
$preview($input);
$confirm($input);
ok(array_slice(Fixture::$writes,2)===[[0x1110,[1]],[0x1110,[0]]] && $dev->snapshot()['tou']===$desired,
    'Mode changes are separate and preserve the rule');
$input[0]=0;
$input[2]=false;
$preview($input);
$confirm($input);
ok($dev->snapshot()['tou']===array_replace($desired,[1=>0]),'Disable without erasing schedule');
$dev->close();

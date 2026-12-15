<?php
require __DIR__.'/grid.php';
$dev=new SofarDevice();
(new ReflectionProperty($dev,'sock'))->setValue($dev,fopen('fixture://fake','r+'));
Fixture::$writes=[];
seed(0x1060,[1]);
seed(0x106A,[1,50]);
seed(0x1184,[0,0]);
seed(0x1044,[0,1,1,5000,0,0,420,3500,3500,20,90,74,4500,0,5,0,16,16,16]);
seed(0x1110,[1]);
seed(0x1120,[0,1,0,5947,80,0,5000,257,3103,127,0,0,0,0,0,0]);
seed(0x042C,array_map('intval',explode(' ',date('y n j G i s'))));
$winter=$dev->readPcc();
$summer=$winter;
$summer['mode']=0;
$summer['bat'][9]=80;

class SeasonHarness extends SofarEnergyManager {
    public $seasonAllowed=false;
    public $summer=20;
    function ReadPropertyBoolean($k){return $k==='SeasonWrite'?$this->seasonAllowed:$this->enabled;}
    function ReadPropertyInteger($k){return $k==='SummerReserve'?$this->summer:80;}
}
$editor=new SeasonHarness();
$invoke=new ReflectionMethod(SofarEnergyManager::class,'seasonAction');
if (PHP_VERSION_ID < 80100) $invoke->setAccessible(true);
$run=function($action,$input=1) use ($dev,$editor,$invoke) {
    $ticket=json_decode($editor->GetBuffer('Pending'),true);
    $editor->SetBuffer('Pending','');
    $invoke->invoke($editor,$dev,'Season'.$action,$input,$ticket);
};
$run('Read',0);
ok(str_contains($editor->GetValue('SeasonStatus'),'Passiv-Timeout aus'),'Read profile and disabled timeout');
$run('Preview');
ok(!$editor->GetBuffer('Pending'),'Season permission off by default');
reject(fn()=>$run('Confirm'),'gesperrt');
$editor->seasonAllowed=true;
$editor->enabled=false;
$run('Preview');
ok(!$editor->GetBuffer('Pending'),'Separate global lock');
$editor->enabled=true;
reject(fn()=>$run('Preview',0),'auswählen');
reject(fn()=>$run('Preview',2),'bereits eingestellt');
reject(fn()=>$dev->seasonPlan($winter,[1,9]),'Netzreserve');
reject(fn()=>$dev->seasonPlan($winter,[2,70]),'Regel 0');
reject(fn()=>$dev->seasonPlan($winter,[1,100]),'Netzreserve');
reject(fn()=>$dev->seasonPlan(array_replace($winter,['mode'=>3]),[1,20]),'Nur aus');
foreach ([0=>1,1=>2,2=>9,10=>95,14=>0,15=>1] as $idx=>$bad) {
    $invalid=$winter;
    $invalid['bat'][$idx]=$bad;
    reject(fn()=>$dev->seasonPlan($invalid,[1,20]),'Batterie 1');
}
$run('Preview');
$editor->summer=50;
reject(fn()=>$run('Confirm'),'Neue Saisonvorschau');
$editor->summer=20;
$run('Preview');
seed(0x106B,[51]);
reject(fn()=>$run('Confirm'),'geändert');
seed(0x106B,[50]);
$run('Preview');
$ticket=json_decode($editor->GetBuffer('Pending'),true);
reject(fn()=>$dev->confirmSeason([1,20],$ticket['hash'],time()-1),'abgelaufen');
seed(0x0404,[4]);
reject(fn()=>$run('Confirm'),'Netzbetrieb');
seed(0x0404,[2]);
ok(Fixture::$writes===[],'No writes until confirmation');
$run('Preview');
$run('Confirm');
$frame=array_replace(array_slice($winter['bat'],0,16),[9=>80,15=>1]);
ok(Fixture::$writes===[[0x1110,[0]],[0x1044,$frame]] && $dev->readPcc()===$summer,
    'Summer enters self-use then changes only on-grid DOD');
reject(fn()=>$run('Confirm'),'Neue Saisonvorschau');
reject(fn()=>$run('Preview'),'bereits eingestellt');
$run('Preview',2);
$run('Confirm',2);
ok(array_slice(Fixture::$writes,2)===[[0x1044,array_replace($frame,[9=>20])],[0x1110,[1]]]
    && $dev->readPcc()===$winter,'Winter restores DOD before tariff, preserving EPS, tariff and PCC');
seed(0x1110,[0]);
seed(0x104D,[80]);
$run('Preview',2);
Fixture::$modify=static function($q,$reply){
    if ($q['fc']===16 && $q['a']===0x1044) seed(0x104E,[89]);
    return $reply;
};
reject(fn()=>$run('Confirm',2),'abweichend');
ok(count(Fixture::$writes)===5 && $dev->snapshot()['mode']===0 &&
    str_contains($dev->registerMismatch(),'0x104E'),'Stop on EPS drift, no retry and no subsequent activation');
$dev->close();

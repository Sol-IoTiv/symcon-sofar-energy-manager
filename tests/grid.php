<?php
// Synthetic device only. Re-use the protocol suite and open a fresh fake connection.
require __DIR__.'/protocol.php';
class IPSModule {
    public $fields=[], $variables=[], $attributes=[], $buffers=[], $enabled=true, $ms=0;
    function GetValue($k){return $this->variables[$k]??'';}
    function SetValue($k,$v){$this->variables[$k]=$v;}
    function SetBuffer($k,$v){$this->buffers[$k]=$v;}
    function UpdateFormField($k,$field,$value){$this->fields[$k]=$value;}
    function ReadPropertyBoolean($k){return $this->enabled;}
    function ReadPropertyInteger($k){return 0;}
    function WriteAttributeString($k,$v){$this->attributes[$k]=$v;}
    function ReadAttributeString($k){return $this->attributes[$k]??'';}
    function SetTimerInterval($k,$ms){$this->ms=$ms;}
    function LogMessage($msg,$level){}
}
const KL_MESSAGE=0;
require __DIR__.'/../SofarEnergyManager/module.php';
$module=new SofarEnergyManager();
$method=new ReflectionMethod($module,'gridAction');
if (PHP_VERSION_ID < 80100) $method->setAccessible(true);
$sofar=new SofarDevice();
(new ReflectionProperty($sofar,'sock'))->setValue($sofar,fopen('fixture://fake','r+'));
Fixture::$ignore=false;
Fixture::$writes=[];
seed(0x44,[0x0124]);
seed(0x1110,[0]);
seed(0x104D,[20,90]);
seed(0x1120,[0,0,512,768,98,0,1000,257,3103,127,0,0,0,0,0,0]);
seed(0x0644,[2000]);
seed(0x0668,[42]);
$now=new DateTimeImmutable();
$days=($now->format('md')==='1231') ? 0 : 1;
if ($days===0 && $now->format('Hi')>='2353') exit("No allowable window at year end\n");
$rtc=array_map('intval',explode(' ',$now->format('y n j G i s')));
seed(0x042C,$rtc);
$initial=$sofar->snapshot();
$action=function($name,$value=0,$ticket=null)use($method,$module,$sofar){
    $job=json_decode($module->ReadAttributeString('ChargeJob'),true)?:[];
    $method->invoke($module,$sofar,$name,$value,$ticket,$job);
};
$preview=function()use($action,$module,$days){
    $action('GridPreview',$days);
    return json_decode($module->buffers['Pending']??'',true);
};
$module->enabled=false;
ok($preview()===null,'No code without write permission');
$module->enabled=true;
$ticket=$preview();
ok(strlen($ticket['code'])===6 && !Fixture::$writes,'Preview has no writes');
$start=function($ticket,$checked=true)use($action,$days){
    $action('GridStart',json_encode([$days,$ticket['code'],$checked]),$ticket);
};
reject(fn()=>$start($ticket,false),'Tarifregeln');
reject(fn()=>$start(array_replace($ticket,['until'=>time()-1])),'Startcode');
reject(fn()=>$action('GridStart',json_encode([$days,'000000',true]),$ticket),'Startcode');
seed(0x0644,[0]);
reject(fn()=>$start($ticket),'BMS');
seed(0x0644,[2000]);
seed(0x042D,[0]);
reject(fn()=>$start($ticket),'Geräteuhr');
seed(0x042C,$rtc);
seed(0x1124,[91]);
reject(fn()=>$start($ticket),'geändert');
seed(0x1124,[98]);
seed(0x0608,[80]); seed(0x0668,[80]);
reject(fn()=>$preview(),'Ladeziel');
seed(0x0608,[42]); seed(0x0668,[42]);
ok(!Fixture::$writes,'No commands on blocked starts');
$start($preview());
$active=$sofar->snapshot();
ok($active['mode']===1 && $active['tou'][1]===1 && $active['tou'][4]===80 &&
    $active['tou'][6]===1000 && $module->ms===60000,'Start, charge cap and supervision');
ok($active['tou'][7]===((int)date('n')*256+(int)date('j')) &&
    $active['tou'][9] === ((1<<(date('N')-1))|(1<<(date('N',strtotime("+$days day"))-1))), 'Date and weekday restriction');
$action('Poll');
ok(count(Fixture::$writes)===2,'No repeat on normal poll');
seed(0x1124,[72]);
reject(fn()=>$action('Poll'),'Externe Änderung');
ok(count(Fixture::$writes)===2,'External rule preserved');
seed(0x1124,[80]);
seed(0x0608,[80]); seed(0x0668,[80]);
$action('Poll');
ok($sofar->snapshot()===$initial && !$module->ms && !$module->ReadAttributeString('ChargeJob'),'Target restores original mode and rule');
seed(0x0608,[42]); seed(0x0668,[42]);
$start($preview());
$action('GridStop');
ok($sofar->snapshot()===$initial,'Manual stop restores initial settings');
$start($preview());
$job=json_decode($module->ReadAttributeString('ChargeJob'),true);
$job['end']=time()-1;
$module->WriteAttributeString('ChargeJob',json_encode($job));
$action('Poll');
ok($sofar->snapshot()===$initial,'Deadline restores initial settings');
$start($preview());
Fixture::$ignore=true;
reject(fn()=>$action('GridStop'),'Rücklesung');
$count=count(Fixture::$writes);
reject(fn()=>$action('Poll'),'Moduswechsel unbestätigt');
ok($count===count(Fixture::$writes),'No blind retry after unconfirmed restore');
Fixture::$ignore=false;
$action('GridStop');
ok($sofar->snapshot()===$initial,'Manual recovery');
ok(!array_diff(array_column(Fixture::$writes,0),[0x1120,0x1110]),'Only mode and tariff registers');
$sofar->close();

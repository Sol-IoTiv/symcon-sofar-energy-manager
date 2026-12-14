<?php
// The fixture mutates responses, never the module's requests. No network used.
require __DIR__.'/grid.php';

function fakeDevice(): SofarDevice {
    $dev=new SofarDevice();
    (new ReflectionProperty($dev,'sock'))->setValue($dev,fopen('fixture://fake','r+'));
    return $dev;
}
function traceCase(callable $change, array $needles, int $writes=1, bool $success=false): array {
    global $initial,$days;
    seed(0x1110,[0]);
    seed(0x1120,$initial['tou']);
    Fixture::$writes=[];
    Fixture::$modify=null;
    $dev=fakeDevice();
    $plan=$dev->gridPlan($dev->snapshot(),$days);
    Fixture::$modify=$change;
    $error='';
    try {
        $dev->startGrid($days,$plan['hash'],time()+60,static function($job){});
    } catch (RuntimeException $e) {
        $error=$e->getMessage();
    } finally {
        Fixture::$modify=null;
        $dev->close();
    }
    $msg=$error.' | '.$dev->report();
    foreach($needles as $needle) {
        if (!str_contains($msg,$needle)) throw new Exception('Fehlt '.$needle.' in '.$msg);
    }
    ok(count(Fixture::$writes)===$writes && !str_contains($msg,'SP2DEMO') &&
       (($error==='')===$success),implode(' / ',$needles));
    return [$dev,$error];
}
function onWrite(callable $change): callable {
    return static fn($q,$r)=>$q['fc']===16 ? $change($r) : $r;
}
traceCase(fn($q,$r)=>'', ['Vorprüfung','FC03','MBAP-Kopf 0/7','kein FC16 versucht'],0);
[$failed,$reason]=traceCase(onWrite(fn($r)=>''),['Tarifregel 0 aktivieren','FC16 (0x10) 0x1120 × 16',
    'gesendet 45 Byte','MBAP-Kopf 0/7','quittiert 0','nicht erneut senden']);
traceCase(onWrite(fn($r)=>substr($r,0,3)),['MBAP-Kopf 3/7']);
traceCase(onWrite(fn($r)=>substr($r,0,9)),['Antwortdaten 2/5']);
traceCase(onWrite(fn($r)=>substr_replace($r,pack('n',999),0,2)),['Fremde Transaktions-ID 999']);
traceCase(onWrite(fn($r)=>substr_replace($r,pack('n',1),2,2)),['Protokoll-ID ungleich 0']);
traceCase(onWrite(fn($r)=>substr_replace($r,pack('n',255),4,2)),['Ungültige MBAP-Länge 255']);
traceCase(onWrite(fn($r)=>substr_replace($r,chr(3),6,1)),['Geräteadresse abweichend']);
traceCase(onWrite(fn($r)=>substr_replace($r,chr(6),7,1)),['Falscher Funktionscode 0x06']);
traceCase(onWrite(fn($r)=>substr_replace($r,pack('nn',0x1110,1),8,4)),['Falsche Quittung 0x1110 × 1']);
foreach ([2=>'Registeradresse',3=>'Datenwert',6=>'beschäftigt',11=>'Zielgerät'] as $code=>$name) {
    traceCase(onWrite(fn($r)=>substr($r,0,4).pack('nCCC',3,1,0x90,$code)),
        [sprintf('Modbus-Ausnahme 0x%02X',$code),$name]);
}
traceCase(fn($q,$r)=>$q['fc']===3 && $q['a']===0x1120 ? '' : $r,
    ['Regelprüfung 1','FC03 (0x03) 0x1120','quittiert 1, rückgelesen 0']);
traceCase(fn($q,$r)=>$q['fc']===3 && $q['a']===0x1120 ? substr($r,0,-2).pack('n',4) : $r,
    ['SOFAR 0x112F meldet Fehler 4']);
traceCase(fn($q,$r)=>$q['fc']===3 && $q['a']===0x1120 ? substr_replace($r,pack('n',70),17,2) : $r,
    ['Rücklesung abweichend','0x1124 Soll 80 Ist 70','unerwarteter Wert']);
traceCase(fn($q,$r)=>$q['fc']===3 && Fixture::$writes && $q['a']===0x445 ? '' : $r,
    ['Nachprüfung','0x0445','quittiert 1, rückgelesen 0']);
traceCase(fn($q,$r)=>$q['fc']===16 && $q['a']===0x1110 ? '' : $r,
    ['Tarifzeit einschalten','0x1110 × 1','FC16 versucht 2, quittiert 1, rückgelesen 1'],2);
$i=0;
traceCase(function($q,$r)use(&$i){
    if($q['fc']===3 && $q['a']===0x1120 && ++$i===1) return substr($r,0,-2).pack('n',1);
    return $r;
},['0x112F Soll 0 Ist 1','alle 16 Wörter identisch','2 Prüfungen','rückgelesen 2'],2,true);
traceCase(fn($q,$r)=>$q['fc']===3 && $q['a']===0x1120 ? substr_replace($r,pack('n',3),9,2) : $r,
    ['unerwarteter Wert','0x1120 Soll 0 Ist 3']);
[$success,$empty]=traceCase(fn($q,$r)=>$r,['Tarifzeit einschalten','0x1110 × 1',
    'gesendet 15 Byte','FC16 versucht 2, quittiert 2, rückgelesen 2'],2,true);

$record=new ReflectionMethod($module,'recordTrace');
if (PHP_VERSION_ID < 80100) $record->setAccessible(true);
$record->invoke($module,$failed,'GridStart',$reason);
$log=$module->GetValue('WriteTrace');
$record->invoke($module,fakeDevice(),'Poll','');
$record->invoke($module,fakeDevice(),'Read','');
ok($module->GetValue('LastFault')===$log && $module->GetValue('WriteTrace')===$log &&
   str_contains($module->GetValue('ReadTrace'),'kein FC16 versucht'),'Read and timer preserve failed write');
$record->invoke($module,$success,'GridStart',$empty);
ok(str_contains($module->GetValue('WriteTrace'),$reason) &&
   $module->GetValue('LastFault')===$log,'Success retains prior failure');
for ($i=0;$i<5;$i++) $record->invoke($module,$success,'GridStart',$empty);
ok(count(explode("\n",$module->GetValue('WriteTrace')))===4,'History bounded to four actions');

$failure=new ReflectionMethod(SofarDevice::class,'readFailure');
if (PHP_VERSION_ID < 80100) $failure->setAccessible(true);
ok($failure->invoke(null,['timed_out'=>true,'eof'=>true])==='Zeitüberschreitung','Timeout has priority over EOF');
ok($failure->invoke(null,['eof'=>true])==='Verbindung beendet','Peer closed the connection');
ok($failure->invoke(null,[])==='Lesefehler','Unspecified read failure');

// The mode register succeeded, then multiple other words changed in the same snapshot.
[$conflict,$error]=traceCase(function($q,$r) {
    if (count(Fixture::$writes)!==2 || $q['fc']!==3) return $r;
    if ($q['a']===0x1110 && $q['n']===36) {
        foreach ([0x1111=>9,0x111F=>1,0x1124=>77,0x1130=>21,0x1133=>22] as $addr=>$v) {
            $r=substr_replace($r,pack('n',$v),9+2*($addr-0x1110),2);
        }
    }
    if ($q['a']===0x1044) {
        $r=substr_replace($r,pack('n',19),9+2*9,2);
        $r=substr_replace($r,pack('n',65535),9+2*18,2);
    }
    return $r;
},['Konfiguration abweichend','0x1111 (4369)','weitere Abweichungen 6'],2);
$detail=$conflict->registerMismatch();
foreach (['0x1111 (4369) · Zeitplan · vorher 0 · Soll 0 · Ist 9',
          '0x111F (4383) · Zeitplan · vorher 0 · Soll 0 · Ist 1',
          '0x1124 (4388) · Tarifregel · vorher 80 · Soll 80 · Ist 77',
          '0x1130 (4400) · Spitzenkappung · vorher 0 · Soll 0 · Ist 21',
          '0x1133 (4403) · Spitzenkappung · vorher 500 · Soll 500 · Ist 22',
          '0x104D (4173) · Batterie · vorher 20 · Soll 20 · Ist 19',
          '0x1056 (4182) · Batterie · vorher 0 · Soll 0 · Ist 65535',
          '0x1110 (4368) · Betriebsart · vorher 0 · Soll 1 · Ist 1'] as $entry) {
    ok(str_contains($detail,$entry),$entry);
}
ok(!str_contains($detail,$initial['device']) && !str_contains($detail,'SP2DEMO') &&
   !str_contains($detail,'0x104E') && str_contains($detail,'Wie angefordert geändert'),'Redaction and exact changes only');
$record->invoke($module,$conflict,'GridStart',$error);
$stored=$module->GetValue('RegisterDiff');
ok(str_contains($stored,$detail) && str_contains($stored,'Netzladung starten'),'Record complete failure');
$record->invoke($module,$success,'Poll','');
$record->invoke($module,fakeDevice(),'Read','');
ok($module->GetValue('RegisterDiff')===$stored,'Recovery and reads preserve register mismatch');
for ($i=0;$i<5;$i++) $record->invoke($module,$conflict,'GridStart',$error);
ok(count(explode("\n\n",$module->GetValue('RegisterDiff')))===4,'History bounded to four register failures');

<?php
// Synthetic device, no network or Symcon connection.
require __DIR__.'/../SofarEnergyManager/SofarDevice.php';
$sofar = new SofarDevice();
class Fixture {
    public $context;
    public static array $regs=[];
    public static array $writes=[];
    public static bool $ignore=false;
    public static $modify=null;
    private string $r='';
    function stream_open($path,$mode,$options,&$opened_path){return true;}
    function stream_eof(){return false;}
    function stream_read($n){$s=substr($this->r,0,$n);$this->r=substr($this->r,$n);return $s;}
    function stream_write($data){
        $q=unpack('ntx/np/nlen/Cunit/Cfc/na/nn',$data);
        ['a'=>$a,'n'=>$n,'fc'=>$fc]=$q;
        if($q['len']!==strlen($data)-6 || $q['unit']!==1 || $q['p']!==0) throw new Exception('MBAP');
        if($fc===3) {
            $r=pack('CC',3,$n*2);
            for($i=0;$i<$n;$i++) $r.=pack('n',self::$regs[$a+$i]);
        } elseif($fc===16 && ord($data[12])===$n*2 && strlen($data)===13+$n*2) {
            $r=substr($data,7,5);
            $w=array_values(unpack('n*',substr($data,13)));
            self::$writes[]=[$a,$w];
            if (!self::$ignore) {
                if($n>1 && $w[15]===1) $w[15]=0;
                foreach($w as $j=>$v)self::$regs[$a+$j]=$v;
            }
        } else throw new Exception('Unerwartetes Telegramm');
        $this->r=pack('nnnC',$q['tx'],0,strlen($r)+1,1).$r;
        if (self::$modify) $this->r=(self::$modify)($q,$this->r);
        return strlen($data);
    }
}
stream_wrapper_register('fixture',Fixture::class);
function seed($a,$values){foreach($values as $i=>$v) Fixture::$regs[$a+$i]=$v;}
seed(0x445,array_values(unpack('n*',"SP2DEMO0000000  V0010V1212020V1212020V121202")));
seed(0x44,[0x0124]);
seed(0x1044,array_fill(0,19,0));
seed(0x104d,[75,85]);
seed(0x1110,[0,0,1,512,768,1024,1280,0,500,0,500,0,0,0,0,0,0,0,256,512,95,0,800,257,3103,127,0,0,0,0,0,0,0,500,0,500]);
seed(0x0404,[2]);
seed(0x0488,[65436]);
seed(0x0604,[3000,65535,65486,27,42,99,150]);
seed(0x0684,[0,120,0,40,0,200,0,0,0,80,0,0,0,20]);
(new ReflectionProperty($sofar,'sock'))->setValue($sofar,fopen('fixture://fake','r+'));
function ok($b,$msg){if(!$b)throw new Exception($msg);echo "OK $msg\n";}
function reject($f,$needle){
    try {$f();} catch (RuntimeException $e){ok(str_contains($e->getMessage(),$needle),$needle);return;}
    throw new Exception('Erwartete Sperre fehlt: '.$needle);
}

$d=$sofar->snapshot();
$values=$sofar->measurements(['Grid','Battery','SOC','PVToday']);
ok(count($values)===4 && $values['Grid']==-1 && $values['Battery']==-0.5 && $values['SOC']===42 && $values['PVToday']==1.2,'Signed and unsigned scaling');
ok($sofar->measurements([])===[],'Skip all existing measurements');
ok($d['mode']===0 && $d['tou'][4]===95 && $d['bat'][9]===75,'Register mapping');
$in=[1,2,100];
$p=$sofar->plan($d,$in);
reject(fn()=>$sofar->plan($d,[1,0,100]),'Keine Änderung');
reject(fn()=>$sofar->plan($d,[1,1,100]),'Tarifregel');
foreach([3,5,6,9] as $mode)reject(fn()=>$sofar->plan($d,[1,$mode,100]),'Modus gesperrt');
$tar=[2,0,80];
foreach([0,29,101] as $n)reject(fn()=>$sofar->plan($d,[2,0,$n]),'Ziel außerhalb');
reject(fn()=>$sofar->plan($d,[3,0,80]),'Test wählen');
reject(fn()=>$sofar->confirm($in,$p['hash'],time()-1),'abgelaufen');
Fixture::$regs[0x0404]=4;
reject(fn()=>$sofar->confirm($in,$p['hash'],time()+60),'Wechselrichter nicht');
Fixture::$regs[0x0404]=2;
Fixture::$regs[0x1113]=1024;
reject(fn()=>$sofar->confirm($in,$p['hash'],time()+60),'Einstellungen geändert');
Fixture::$regs[0x1113]=512;
ok(!Fixture::$writes,'No writes on failed checks');
$sofar->confirm($tar,$sofar->plan($d,$tar)['hash'],time()+60);
ok(Fixture::$writes[0][0]===0x1120 && array_keys(array_diff_assoc(Fixture::$writes[0][1],$d['tou']))===[4,15],'Only tariff target and commit flag changed');
$d=$sofar->snapshot();
$sofar->confirm($in,$sofar->plan($d,$in)['hash'],time()+60);
ok(Fixture::$writes[1]===[0x1110,[2]],'Mode with readback');
Fixture::$ignore=true;
$back=[1,0,100];
reject(fn()=>$sofar->confirm($back,$sofar->plan($sofar->snapshot(),$back)['hash'],time()+60),'Rücklesung abweichend');
ok(count(Fixture::$writes)===3,'No write retry');
Fixture::$regs[0x44]=0x0129;
reject(fn()=>$sofar->snapshot(),'Firmware');
$sofar->close();

<?php
// Exercise the packaged service and controller. SQLite adapter for these queries only.
namespace think\facade {
class Db {
    public static $pdo;
    public static function name($name){return new Query($name);}
    public static function transaction($cb){self::$pdo->beginTransaction();try{$a=$cb();self::$pdo->commit();return $a;}catch(\Throwable $e){self::$pdo->rollBack();throw $e;}}
}
class Query {
    private $t,$w=[];
    function __construct($t){$this->t=$t;}
    function whereIn($field,$vals){$this->w[]=$field.' IN ('.implode(',',array_map('intval',$vals)).')';return $this;}
    function count(){return count($this->select()->toArray());}
    function delete(){return Db::$pdo->exec('DELETE FROM'.$this->sql());}
    function lock($x){return $this;}
    function order(...$args){return $this;}
    function where($key,$op=null,$v=null){
        if($key instanceof \Closure){ // reservedLoss predicate for the zero-reserve test records
            $this->w[]="(status='success' OR (status='gathering' AND expire_time>".time()."))";
        }else{
            if(func_num_args()===2){$v=$op;$op='=';}
            $this->w[]=$key.' '.$op.' '.Db::$pdo->quote((string)$v);
        }
        return $this;
    }
    function sql(){return ' '.$this->t.($this->w?' WHERE '.implode(' AND ',$this->w):'');}
    function select(){return new Rows(Db::$pdo->query('SELECT * FROM'.$this->sql())->fetchAll(\PDO::FETCH_ASSOC));}
    function find($id=null){if($id)$this->where('id',$id);return $this->select()->toArray()[0]??null;}
    function column($a,$b){return array_column($this->select()->toArray(),null,$b);}
    function sum($k){return Db::$pdo->query("SELECT sum($k) FROM".$this->sql())->fetchColumn()?:0;}
    function update($vals){$p=[];foreach($vals as $k=>$v)$p[]=$k.'='.Db::$pdo->quote((string)$v);return Db::$pdo->exec('UPDATE '.$this->t.' SET '.implode(',',$p).($this->w?' WHERE '.implode(' AND ',$this->w):''));}
}
class Rows implements \IteratorAggregate {
    private $a;
    function __construct($a){$this->a=$a;}
    function toArray(){return $this->a;}
    function getIterator():\Traversable{return new \ArrayIterator($this->a);}
}
}
namespace app\event\controller {class PluginAdminBaseController {public $request;}}
namespace app\admin\model {class PluginModel {function checkPlugin(...$args){return true;}}}
namespace {
use think\facade\Db;
use addon\six_notify\controller\AdminController;
use addon\six_notify\logic\Vault;
function json($r){return $r;}function lang($v){return $v;}function get_admin_id(){return 1;}function active_log(...$args){}
$root=getenv('SIX_PACKAGE_ROOT') ?: __DIR__.'/../public/plugins/addon/six_notify';
require $root.'/logic/Events.php';
require $root.'/logic/Vault.php';
require $root.'/logic/Transport.php';
require $root.'/controller/AdminController.php';
$db=Db::$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE addon_six_notify_channel(id INTEGER,name TEXT,enabled INTEGER,kind TEXT,revision INTEGER,config TEXT);
CREATE TABLE addon_six_notify_rule(event TEXT,channel_ids TEXT,template TEXT);");
$bad=0;
function inspectResult($case,$ok,$out){global $bad;if(!$ok)$bad++;echo 'CHECK '.$case.' '.json_encode($out,JSON_UNESCAPED_UNICODE).' '.($ok?'PASS':'FAIL').PHP_EOL;}
putenv('SIX_NOTIFY_KEY='.bin2hex(random_bytes(24)));
$db->prepare("INSERT INTO addon_six_notify_channel VALUES(1,'ops',1,'webhook',1,?)")->execute([Vault::seal(['url'=>'https://example.invalid/events'])]);
$ctrl=new AdminController();$ctrl->request=new class {public $p=[];function param(){return $this->p;}};
$get=function()use($ctrl){return $ctrl->setup()['data']['channels'][0];};
$save=function($row)use($ctrl){$ctrl->request->p=$row+['config'=>[]];return $ctrl->channel();};
$a=$b=$get();$a['enabled']=0;$first=$save($a);inspectResult('notify_off',$first['status']===200 && !$get()['enabled'],$first);
$b['name']='ops-new';$second=$save($b);
inspectResult('notify_old_tab',$second['status']===400 && !$get()['enabled'],[$second,$get()['enabled']]);
$fresh=$get();$fresh['name']='ops-other';$next=$save($fresh);
inspectResult('notify_refresh',$next['status']===200 && !$get()['enabled'] && $get()['name']==='ops-other',[$next,$get()['enabled']]);
$db->exec("INSERT INTO addon_six_notify_rule VALUES('order_pay','[]','')");
$event=function()use($ctrl){return array_column($ctrl->setup()['data']['events'],null,'key')['order_pay'];};
$initial=$event();
$ctrl->request->p=['event'=>'order_pay','channel_ids'=>[1],'edit_version'=>$initial['channels_version']??null];
$ok=$ctrl->rule();
$ctrl->request->p['channel_ids']=[];
$stale=$ctrl->rule();
inspectResult('rule_old_tab',$ok['status']===200 && $stale['status']===400 && $event()['channel_ids']===[1],[$ok['status'],$stale['status'],$event()['channel_ids']]);
$ctrl->request->p=['event'=>'order_pay','template'=>'paid {amount}','edit_version'=>$initial['template_version']??null];
$ok=$ctrl->template();
$ctrl->request->p['template']='old edit';
$stale=$ctrl->template();
inspectResult('template_old_tab',$ok['status']===200 && $stale['status']===400 && $event()['template']==='paid {amount}',[$ok['status'],$stale['status'],$event()['template']]);
$ctrl->request->p=['id'=>1,'edit_version'=>$fresh['edit_version']??null];
$stale=$ctrl->remove();
inspectResult('remove_old_tab',$stale['status']===400 && $db->query("SELECT count(*) FROM addon_six_notify_channel")->fetchColumn()==1,[$stale['status']]);
if($stale['status']===400){
    $ctrl->request->p=$get();$ok=$ctrl->remove();
    inspectResult('remove_refresh',$ok['status']===200 && $db->query("SELECT count(*) FROM addon_six_notify_channel")->fetchColumn()==0 && $event()['channel_ids']===[],[$ok['status']]);
}
exit($bad);
}

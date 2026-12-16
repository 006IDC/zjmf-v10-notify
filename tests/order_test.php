<?php
// The public V10 order detail response, with only fields consumed by the addon.
namespace app\common\model {
    final class OrderModel {
        public static $order;
        public function indexOrder($id) {return self::$order;}
    }
}
namespace {
    use app\common\model\OrderModel;
    use addon\six_notify\logic\Events;
    require (getenv('SIX_PACKAGE_ROOT') ?: dirname(__DIR__).'/public/plugins/addon/six_notify').'/logic/Events.php';
    function configuration($key) {return '测试站';}
    function verify($actual,$expected) {if ($actual!==$expected) throw new RuntimeException('unexpected notification: '.var_export($actual,true));}
    $p=['key'=>'order_pay','id'=>'101','time'=>1,'template'=>'{product_name} / {order_type} / {payment_method} / {client_id} / {client_name}'];
    OrderModel::$order=['id'=>101,'type'=>'new','amount'=>'100.00','status'=>'Unpaid','client_id'=>9,'client_name'=>'测试用户',
        'gateway'=>'线下支付','gateway_sign'=>'UserCustom','credit'=>'20.00','items'=>[
          ['host_id'=>1,'product_name'=>'主机A','description'=>'配置详情'],
          ['host_id'=>2,'product_name'=>'主机A'],
          ['host_id'=>3,'product_name'=>'备份'],
          ['host_id'=>0,'product_name'=>'私有描述'],
        ]];
    $o=&OrderModel::$order;
    verify(Events::message($p),null);
    $o['status']='Paid';
    verify(Events::message($p),'主机A、备份 / 新购 / 余额支付 + 线下支付 / 9 / 测试用户');
    $o['items']=[['host_id'=>7,'product_name'=>'私有备注=>1=>2=>3','description'=>'私有备注:12 价格 3']];
    $o['gateway_sign']='credit';$o['credit']='100.00';$o['type']='artificial';
    verify(Events::message($p),'— / 人工订单 / 余额支付 / 9 / 测试用户');
    $o['type']='new';$o['client_name']='13'.str_repeat('0',9);
    verify(Events::message($p),'— / 新购 / 余额支付 / 9 / —');
    $o['is_recycle']=1;
    verify(Events::message($p),null);
    echo "Order variables, multiple items, mixed payments and privacy passed\n";
}

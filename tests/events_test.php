<?php
use addon\six_notify\logic\{Events,Vault};

$root=getenv('SIX_PACKAGE_ROOT') ?: dirname(__DIR__).'/public/plugins/addon/six_notify';
require $root.'/logic/Events.php';
require $root.'/logic/Vault.php';
function expectValue($ok,$msg){if (!$ok) throw new RuntimeException($msg);}
expectValue(count(Events::DEFINITIONS)===16,'event count');
expectValue(!Events::available('unknown_event'),'reject unknown event');
foreach (Events::DEFINITIONS as $key=>$definition) {
    expectValue(Events::available($key),'known events need no other addon: '.$key);
    $d=Events::describe($key);
    $text=Events::render($d['default_template'],$d['variables']);
    expectValue(strpos($text,$definition[1])!==false && strpos($text,'{')===false,$key);
}
foreach (['','{password}','{phone}','{unclosed','{time}}',str_repeat('测',668)] as $bad) {
    try { Events::render($bad,['time'=>'test']); throw new RuntimeException('unsafe template'); }
    catch (InvalidArgumentException $e) {}
}
expectValue(Events::identity('order_pay','42')===Events::identity('order_pay','42'),'dedup');
expectValue(Events::identity('client_reply_ticket','42')!==Events::identity('client_reply_ticket','42'),'separate replies');
putenv('SIX_NOTIFY_KEY='.bin2hex(random_bytes(32)));
$cfg=['token'=>'synthetic-only'];
$a=Vault::seal($cfg);
expectValue($a!==Vault::seal($cfg) && Vault::open($a)===$cfg,'authenticated encryption');
putenv('SIX_NOTIFY_KEY='.bin2hex(random_bytes(32)));
try { Vault::open($a);throw new RuntimeException('unexpected decrypt'); }catch (InvalidArgumentException $e) {}
$paid=Events::describe('order_pay')['variables'];
expectValue(Events::render('{client_id}|{client_name}|{order_type}|{product_name}|{payment_method}',$paid)
    ==='1024|示例客户|新购|示例云服务器|余额支付','paid preview');
expectValue(!isset(Events::describe('order_create')['variables']['payment_method']), 'no payment before settlement');
expectValue(!isset(Events::describe('order_recharge')['variables']['product_name']), 'recharge has no product');
$template='{ticket_num} / {ticket_title} / {client_id}';
$notice=['client_id'=>19,'template_param'=>['ticket_num'=>'TK1','subject'=>"退款\n@所有人",'content'=>'正文不转发']];
$data=Events::ticketFields($template,$notice);
expectValue(Events::message(['key'=>'client_create_ticket','id'=>'TK1','time'=>1,'template'=>$template,'fields'=>$data])==='TK1 / 退款 ＠所有人 / 19','ticket event data');
expectValue(Events::ticketFields('{ticket_num}',$notice)===[],'no title kept by default');
expectValue(Events::ticketFields('{client_id}',$notice)===['client_id'=>'19'],'limited ticket fields');
expectValue(isset(Events::describe('host_suspend')['variables']['product_name']),'product name available');
expectValue(!isset(Events::describe('host_delete')['variables']['product_name']),'deleted host has no detail');
function configuration($key){return '示例站点';}
echo "16 events, templates, ticket data, identities, vault passed\n";

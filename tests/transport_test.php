<?php
require (getenv('SIX_PACKAGE_ROOT') ?: dirname(__DIR__).'/public/plugins/addon/six_notify').'/logic/Transport.php';
use addon\six_notify\logic\Transport;
function check($v,$why){if(!$v)throw new RuntimeException($why);}
$delivery='case_001';
$cases=[
 ['wecom',['url'=>'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=abc'],'msgtype'],
 ['feishu',['url'=>'https://open.feishu.cn/open-apis/bot/v2/hook/abc','secret'=>'test'],'sign'],
 ['dingtalk',['url'=>'https://oapi.dingtalk.com/robot/send?access_token=abc','secret'=>'test'],'msgtype'],
 ['telegram',['token'=>'123456789:abcdefghijklmnopqrstuvwxyz','chat_id'=>'-123'],'chat_id'],
 ['webhook',['url'=>'https://receiver.example.org/notify','secret'=>'test'],'sent_at'],
];
foreach($cases as [$kind,$cfg,$key]){
 [$url,$headers,$json]=Transport::buildRequest($kind,$cfg,'测试',$delivery);
 check(strpos($url,'https://')===0,$kind.' url');
 check(array_key_exists($key,json_decode($json,true)),$kind.' body');
 check(count($headers)>0,$kind.' headers');
}
$dingApp=['app_key'=>'ding-example','app_secret'=>'example-test-key','conversation_id'=>'cid-example','robot_code'=>'robot-example'];
[$url,$headers,$body]=Transport::buildRequest('dingtalk',$dingApp,'测试',$delivery);
check($url==='https://api.dingtalk.com/v1.0/robot/groupMessages/send','app robot endpoint');
$d=json_decode($body,true);
check($d['msgKey']==='sampleText' && $d['robotCode']==='robot-example' && $d['openConversationId']==='cid-example','app robot fields');
check(json_decode($d['msgParam'],true)['content']==='测试','app robot text');
check(Transport::interpret('dingtalk_app',200,'{"processQueryKey":"example"}')['status']==='sent','app robot response');
foreach(['http://example.org' ,'https://127.0.0.1/a','https://localhost/a','https://user:pass@example.org/a','https://example.org:8443/a'] as $bad){
 try{Transport::validate('webhook',['url'=>$bad]);throw new RuntimeException('accepted bad URL');}
 catch(InvalidArgumentException $e){}
}
check(Transport::interpret('wecom',200,'{"errcode":0}')['status']==='sent','wecom ok');
check(Transport::interpret('feishu',200,'{"code":19001}')['status']==='failed','feishu business failure');
check(Transport::interpret('telegram',200,'{"ok":true}')['status']==='sent','telegram ok');
check(Transport::interpret('webhook',503,'')['status']==='retry','temporary failure');
check(Transport::interpret('telegram',200,'invalid')['status']==='unknown','invalid response');
$bot=['token'=>'123456789:abcdefghijklmnopqrstuvwxyz','chat_id'=>'-1001234567890'];
Transport::validate('telegram',$bot);
[$url,,$body]=Transport::buildRequest('telegram',$bot,"测试\n余额支付",$delivery);
check($url==='https://api.telegram.org/bot'.$bot['token'].'/sendMessage','telegram method');
check(json_decode($body,true)===['chat_id'=>$bot['chat_id'],'text'=>"测试\n余额支付"],'telegram plain text');
check(Transport::interpret('telegram',200,'{"ok":false,"error_code":403}')['status']==='failed','telegram blocked');
check(Transport::interpret('telegram',429,'{"ok":false,"error_code":429}')['status']==='retry','telegram limit');
echo "transport offline cases passed\n";
foreach (['wecom','feishu','dingtalk','telegram','dingtalk_app'] as $kind) {
    foreach (['{}','[]','{"errcode":null,"code":null,"ok":null,"processQueryKey":""}'] as $body) {
        check(Transport::interpret($kind,200,$body)['status']==='unknown',$kind.' missing receipt must not enable resend');
    }
}
check(Transport::interpret('wecom',200,'{"code":0}')['status']==='unknown','unexpected platform response');
check(Transport::interpret('dingtalk',200,'{"errcode":false}')['status']==='unknown','invalid status type');
check(Transport::interpret('telegram',200,'{"ok":false,"error_code":429}')['status']==='retry','explicit rate limit');
check(Transport::interpret('feishu',200,'{"code":0}')['status']==='sent','feishu accepted');
check(Transport::interpret('dingtalk',200,'{"errcode":0}')['status']==='sent','ding accepted');
echo "incomplete receipt guard passed\n";

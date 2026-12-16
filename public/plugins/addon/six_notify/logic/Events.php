<?php
namespace addon\six_notify\logic;

use app\common\model\{HostModel,OrderModel};

final class Events
{
    public const DEFINITIONS=[
        'client_register'=>['用户','新用户注册','client_id'],
        'order_create'=>['订单','新订单创建','order_id'],
        'order_pay'=>['订单','订单支付成功','order_id'],
        'order_recharge'=>['订单','充值成功','order_id'],
        'host_active'=>['产品','产品开通成功','host_id'],
        'host_create_fail'=>['产品','产品开通失败','host_id'],
        'host_suspend'=>['产品','产品暂停','host_id'],
        'host_unsuspend'=>['产品','产品解除暂停','host_id'],
        'host_terminate'=>['产品','产品终止服务','host_id'],
        'host_delete'=>['产品','产品删除','host_id'],
        'client_create_ticket'=>['工单','客户提交新工单','ticket_num'],
        'client_reply_ticket'=>['工单','客户回复工单','ticket_num'],
        'admin_reply_ticket'=>['工单','管理员回复工单','ticket_num'],
        'client_close_ticket'=>['工单','工单关闭','ticket_num'],
        'updownstream_action_failed_notice'=>['运维','上游操作失败','host_id'],
        'host_failed_action'=>['运维','产品待人工处理','wait_handle_host_num'],
    ];
    public const HOST_STATES=[
        'host_active'=>'Active','host_create_fail'=>'Failed','host_suspend'=>'Suspended',
        'host_unsuspend'=>'Active','host_terminate'=>'Deleted',
    ];
    public const NOTICES=['order_pay','order_recharge','client_create_ticket','client_reply_ticket',
        'admin_reply_ticket','client_close_ticket','updownstream_action_failed_notice','host_failed_action'];
    private const ORDER_TYPES=[
        'new'=>'新购','renew'=>'续费','upgrade'=>'升降级','upgrade_config'=>'配置升降级',
        'artificial'=>'人工订单','recharge'=>'充值','on_demand'=>'按需计费',
        'change_billing_cycle'=>'变更周期','combine'=>'合并订单',
    ];
    private const FIELDS=[
        'client_id'=>['客户编号','1024'], 'order_id'=>['订单编号','62018'],
        'host_id'=>['产品编号','1086'],'ticket_num'=>['工单编号','TK10086'],
        'wait_handle_host_num'=>['待处理数量','2'],
    ];

    public static function available(string $key): bool
    {
        // V10 system_notice supplies the event and payload, regardless of which provider produced it.
        return isset(self::DEFINITIONS[$key]);
    }

    public static function describe(string $key): array
    {
        if (!isset(self::DEFINITIONS[$key])) throw new \InvalidArgumentException('未知通知事件');
        [$group,$label,$id]=self::DEFINITIONS[$key];
        [$title,$sample]=self::FIELDS[$id];
        $variables=['site'=>'示例站点','event'=>$label,$id=>$sample,'time'=>'2026-12-15 09:30:00'];
        $text="【{site}】{event}\n".$title."：{".$id."}";
        if ($id==='order_id') {
            $variables+=['amount'=>'128.00','client_id'=>'1024','client_name'=>'示例客户',
                'order_type'=>$key==='order_recharge'?'充值':'新购'];
            if ($key!=='order_recharge') $variables['product_name']='示例云服务器';
            if ($key!=='order_create') $variables['payment_method']=$key==='order_recharge'?'线下转账':'余额支付';
            $text.="\n订单金额：{amount}";
        }
        $text.="\n发生时间：{time}";
        if ($id==='ticket_num') $variables+=['ticket_title'=>'示例开通咨询','client_id'=>'1024'];
        if (isset(self::HOST_STATES[$key])) $variables['product_name']='示例云服务器';
        if ($group==='工单' || $group==='运维' || $key==='host_create_fail') $text.="\n请登录后台查看处理。";
        return compact('key','label','group','variables')+['default_template'=>$text];
    }

    public static function render(string $template,array $values): string
    {
        if (trim($template)==='' || preg_match('/[{}]/',preg_replace('/\{[a-z_]+\}/','',$template))) {
            throw new \InvalidArgumentException('请填写内容并检查变量括号');
        }
        $text=preg_replace_callback('/\{([a-z_]+)\}/',static function ($m) use ($values) {
            if (!array_key_exists($m[1],$values)) throw new \InvalidArgumentException('模板含不可用变量');
            return (string)$values[$m[1]];
        },$template);
        if (strlen($text)>2000) throw new \InvalidArgumentException('消息过长，替换变量后须在 2000 字节内');
        return $text;
    }

    public static function identity(string $key,string $id): string
    {
        if (in_array($key,['client_register','order_create','order_pay','order_recharge','client_create_ticket','host_delete'],true)) {
            return $key.':'.$id;
        }
        // Separate replies to the same ticket do not carry a native reply ID.
        return bin2hex(random_bytes(16));
    }

    // Only expose a short, single-line label. Never fall back to free-form item descriptions.
    private static function label($value,string $fallback='—'): string
    {
        if (!is_scalar($value)) return $fallback;
        $value=trim((string)preg_replace('/[\p{C}\s]+/u',' ',(string)$value));
        if ($value==='') return $fallback;
        $value=str_replace(['@','<','>'],['＠','＜','＞'],$value);
        return mb_strlen($value)>80?mb_substr($value,0,79).'…':$value;
    }

    private static function productNames(array $items): string
    {
        $names=[];
        foreach ($items as $item) {
            if (empty($item['host_id']) || empty($item['product_name'])) continue;
            // V10 may format description separately after using the raw value as a fallback name.
            if (strpos($item['product_name'], '=>')!==false) continue;
            $name=self::label($item['product_name']);
            if ($name===self::label($item['description']??'')) continue;
            $names[$name]=$name;
        }
        if (!$names) return '—';
        return implode('、',array_slice($names,0,3)).(count($names)>3?' 等'.count($names).'种商品':'');
    }

    private static function paymentMethod($order): string
    {
        if (($order['gateway_sign']??'')==='credit') return '余额支付';
        $method=self::label($order['gateway']??'','');
        if ((float)($order['credit']??0)>0) return '余额支付'.($method!==''?' + '.$method:'');
        return $method!==''?$method:'—';
    }

    public static function ticketFields(string $template,array $data): array
    {
        $fields=[];
        if (strpos($template,'{ticket_title}')!==false) {
            $fields['ticket_title']=self::label($data['template_param']['subject']??'');
        }
        if (strpos($template,'{client_id}')!==false) {
            $id=$data['client_id']??null;
            $fields['client_id']=is_numeric($id) && (int)$id>0?(string)(int)$id:'—';
        }
        return $fields;
    }

    public static function message(array $payload): ?string
    {
        if (isset($payload['sample'])) return $payload['sample'];
        $key=$payload['key'];
        $id=$payload['id'];
        [, $label, $field]=self::DEFINITIONS[$key];
        $vars=['site'=>configuration('website_name') ?: 'V10','event'=>$label,$field=>$id,
            'time'=>date('Y-m-d H:i:s',$payload['time'])];
        if ($field==='order_id') {
            $order=(new OrderModel())->indexOrder((int)$id);
            if ($order instanceof \stdClass) return null;
            if (empty($order['id']) || !empty($order['is_recycle'])) return null;
            if ($key!=='order_create' && $order['status']!=='Paid') return null;
            $vars['amount']=(string)$order['amount'];
            $vars['client_id']=$order['client_id']??'—';
            $client=self::label($order['client_name']??'');
            $vars['client_name']=preg_match('/^(?:[+]?[0-9 ()-]{7,}|.+＠[^ ]+\.[^ ]+)$/u',$client)?'—':$client;
            $vars['order_type']=self::ORDER_TYPES[$order['type']??'']??'其他';
            if ($key!=='order_recharge' && strpos($payload['template'],'{product_name}')!==false) {
                $vars['product_name']=in_array($order['type']??'',['artificial','recharge'],true)
                    ? '—' : self::productNames($order['items']??[]);
            }
            if ($key!=='order_create') $vars['payment_method']=self::paymentMethod($order);
        }
        if ($field==='ticket_num') {
            $vars+=array_intersect_key($payload['fields']??[],['ticket_title'=>1,'client_id'=>1]);
        }
        if (isset(self::HOST_STATES[$key])) {
            $host=(new HostModel())->indexHost((int)$id);
            if ($host instanceof \stdClass || ($host['status']??'')!==self::HOST_STATES[$key]) return null;
            $vars['product_name']=self::label($host['product_name']??'');
        }
        return self::render($payload['template'],$vars);
    }
}

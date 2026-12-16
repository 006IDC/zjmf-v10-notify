<?php
namespace addon\six_notify\logic;

use app\admin\model\PluginModel;
use think\facade\Db;

final class Delivery
{
    public const TYPE='six_notify_send';
    public const TABLE='addon_six_notify_delivery';

    public static function capture(string $key,string $id,array $notice=[]): void
    {
        // The host calls these hooks before some status updates. Keep only the
        // identity of the last observed action, never a writable copy of host state.
        if (isset(Events::HOST_STATES[$key])) {
            if (!Db::name('addon_six_notify_rule')->whereIn('event',array_keys(Events::HOST_STATES))
                ->where('channel_ids','<>','[]')->count()) return;
            $identity=self::transition($key,(int)$id);
        }
        $rule=Db::name('addon_six_notify_rule')->where('event',$key)->find();
        $ids=json_decode($rule['channel_ids']??'[]',true);
        if (!$ids || !Events::available($key)) return;
        $identity=$identity??Events::identity($key,$id);
        $payload=compact('key','id')+['time'=>time(),'template'=>$rule['template']?:Events::describe($key)['default_template']];
        if (Events::DEFINITIONS[$key][2]==='ticket_num') {
            $fields=Events::ticketFields($payload['template'],$notice);
            if ($fields) $payload['ticket_fields']=Vault::seal($fields);
        }
        $channels=Db::name('addon_six_notify_channel')->whereIn('id',$ids)->where('enabled',1)->select();
        foreach ($channels as $channel) {
            try { self::enqueue($key,$channel,$identity,$payload); }
            catch (\Throwable $e) { error_log('SixNotify: channel enqueue failed'); }
        }
    }

    private static function transition(string $key,int $hostId): string
    {
        $table=Db::name('addon_six_notify_transition')->getTable();
        $uuid=bin2hex(random_bytes(16));
        // An intervening action starts a new occurrence, including when that
        // action is not itself subscribed. Repeated failures can be new attempts.
        $window=$key==='host_create_fail'?60:86400;
        Db::execute("INSERT INTO {$table} (host_id,event,occurrence,observed) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE occurrence=IF(event=VALUES(event) AND observed>=?,occurrence,VALUES(occurrence)),
            observed=VALUES(observed),event=VALUES(event)",[$hostId,$key,$uuid,time(),time()-$window]);
        $current=Db::name('addon_six_notify_transition')->where('host_id',$hostId)->where('event',$key)->value('occurrence');
        return $key.':'.$hostId.':'.($current?:$uuid);
    }

    public static function enqueue(string $event,array $channel,string $identity,array $payload): void
    {
        $uuid=bin2hex(random_bytes(16));
        $dedup=hash('sha256',$identity.':'.$channel['id']);
        if (Db::name(self::TABLE)->where('dedup',$dedup)->find()) return;
        $time=time();
        Db::name(self::TABLE)->insert([
            'uuid'=>$uuid,'dedup'=>$dedup,'event'=>$event,'is_test'=>isset($payload['sample'])?1:0,
            'channel_id'=>$channel['id'],'revision'=>$channel['revision'],'channel_name'=>$channel['name'],
            'payload'=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
            'status'=>'queued','message'=>'等待原生队列处理','create_time'=>$time,'last_time'=>$time,'due'=>$time+600,
        ]);
        self::schedule($uuid);
    }

    private static function schedule(string $uuid): void
    {
        // V10 routes notification tasks to the independent worker when enabled.
        $result=add_task(['type'=>self::TYPE,'notice'=>true,'description'=>'全渠道消息通知',
            'task_data'=>['uuid'=>$uuid]]);
        if (($result['status']??0)!=200) {
            Db::name(self::TABLE)->where('uuid',$uuid)->where('status','queued')
                ->update(['status'=>'retry','message'=>'入队未确认，稍后重试','due'=>time()+60]);
        }
    }

    private static function target(array $row): ?array
    {
        $channel=Db::name('addon_six_notify_channel')->where('id',$row['channel_id'])->where('enabled',1)
            ->where('revision',$row['revision'])->find();
        if (!$channel || $row['is_test']) return $channel ?: null;
        $ids=Db::name('addon_six_notify_rule')->where('event',$row['event'])->value('channel_ids');
        if (!in_array((int)$row['channel_id'],json_decode($ids?:'[]',true),true) || !Events::available($row['event'])) return null;
        return $channel;
    }

    public static function run(string $uuid): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$uuid)) return 'Failed';
        if (!(new PluginModel())->checkPlugin('SixNotify','addon')) return 'Finish';
        $now=time();
        $won=Db::name(self::TABLE)->where('uuid',$uuid)->where('status','queued')
            ->inc('attempts')->update(['status'=>'sending','message'=>'发送中','last_time'=>$now,'due'=>$now+180]);
        if (!$won) return 'Finish';
        $row=Db::name(self::TABLE)->where('uuid',$uuid)->find();
        $status='cancelled';
        $message='渠道、规则或业务状态已变更';
        $due=0;
        try {
            $channel=self::target($row);
            $payload=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
            if (isset($payload['ticket_fields'])) $payload['fields']=Vault::open($payload['ticket_fields']);
            $text=$channel?Events::message($payload):null;
            if ($channel && $text===null && (int)$row['attempts']===1 && isset(Events::HOST_STATES[$row['event']])) {
                $status='retry';
                $message='等待核对产品状态';
                $due=time()+60;
            }
            if ($text!==null) {
                $config=Vault::open($channel['config']);
                $result=Transport::send($channel['kind'],$config,$text,$uuid);
                $status=$result['status'];
                $message=$result['message'];
                if ($status==='retry') {
                    if ($row['attempts']>=4) {
                        $status='failed';
                        $message.='，自动重试已用完';
                    } else {
                        $due=time()+[1=>60,2=>300,3=>900][$row['attempts']];
                    }
                }
            }
        } catch (\Throwable $e) {
            $status='failed';
            $message='请核对渠道密钥、模板与业务数据';
        }
        Db::name(self::TABLE)->where('uuid',$uuid)->where('status','sending')
            ->update(compact('status','message','due')+['last_time'=>time()]);
        return in_array($status,['failed','unknown'],true)?'Failed':'Finish';
    }

    public static function retry(int $id): void
    {
        $row=Db::name(self::TABLE)->where('id',$id)->where('status','failed')->find();
        if (!$row || !self::target($row)) throw new \InvalidArgumentException('仅能重发配置未变化的失败记录');
        if (!Db::name(self::TABLE)->where('id',$id)->where('status','failed')
            ->update(['status'=>'queued','message'=>'手动重发已提交','last_time'=>time(),'due'=>time()+600])) {
            throw new \InvalidArgumentException('该记录已处理');
        }
        self::schedule($row['uuid']);
    }

    public static function maintain(): void
    {
        $now=time();
        // In-flight crashes cannot safely be replayed. A queued task has never sent.
        Db::name(self::TABLE)->where('status','sending')->where('due','<=',$now)
            ->update(['status'=>'unknown','message'=>'发送中断，请核对接收端']);
        foreach (['retry','queued'] as $state) {
            $rows=Db::name(self::TABLE)->where('status',$state)->where('due','<=',$now)
                ->order('due','asc')->limit(50)->select();
            foreach ($rows as $row) {
                $query=Db::name(self::TABLE)->where('id',$row['id'])->where('status',$state)->where('due',$row['due']);
                if ($row['create_time']<$now-86400) {
                    $query->update(['status'=>'failed','message'=>'等待超过一天，已停止自动投递']);
                } elseif ($query->update(['status'=>'queued','due'=>$now+600,'message'=>'等待原生队列处理'])) {
                    self::schedule($row['uuid']);
                }
            }
        }
        Db::name('addon_six_notify_transition')->where('observed','<',$now-86400)->limit(300)->delete();
        $old=Db::name(self::TABLE)->where('create_time','<',$now-30*86400)
            ->whereIn('status',['sent','cancelled','failed','unknown'])->limit(300)->column('id');
        if ($old) Db::name(self::TABLE)->whereIn('id',$old)->whereIn('status',['sent','cancelled','failed','unknown'])->delete();
    }
}

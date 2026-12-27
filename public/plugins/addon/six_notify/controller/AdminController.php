<?php
namespace addon\six_notify\controller;

use app\event\controller\PluginAdminBaseController;
use app\admin\model\PluginModel;
use think\facade\Db;
use InvalidArgumentException;

class AdminController extends PluginAdminBaseController
{
    private const CHANNEL='addon_six_notify_channel';
    private const RULE='addon_six_notify_rule';

    private function respond(callable $action)
    {
        if (!get_admin_id() || !(new PluginModel())->checkPlugin('SixNotify','addon')) {
            return json(['status'=>403,'msg'=>'请检查插件状态和登录权限']);
        }
        try {
            $data=$action($this->request->param());
            return json(['status'=>200,'msg'=>lang('success_message'),'data'=>$data??[]]);
        } catch (InvalidArgumentException $e) {
            return json(['status'=>400,'msg'=>$e->getMessage()]);
        } catch (\Throwable $e) {
            return json(['status'=>400,'msg'=>'操作失败，请检查输入和插件运行环境']);
        }
    }

    // Editing a name must detect stale forms without invalidating queued messages.
    private static function editVersion(array $row): string
    {
        return hash('sha256',json_encode([(int)$row['id'],$row['name'],(int)$row['revision']],JSON_THROW_ON_ERROR));
    }

    private static function checkChannel(array $p): array
    {
        $row=Db::name(self::CHANNEL)->where('id',(int)($p['id']??0))->lock(true)->find();
        if (!$row || ($p['edit_version']??null)!==self::editVersion($row)) {
            throw new InvalidArgumentException('渠道已更新，请刷新页面核对后再操作');
        }
        return $row;
    }

    private static function updateRule(string $event,string $field,string $value,array $p): array
    {
        return Db::transaction(static function () use ($event,$field,$value,$p) {
            $row=Db::name(self::RULE)->where('event',$event)->lock(true)->find();
            if (!$row || ($p['edit_version']??null)!==hash('sha256',$row[$field])) {
                throw new InvalidArgumentException('通知设置已变化，请刷新页面核对后再保存');
            }
            Db::name(self::RULE)->where('event',$event)->update([$field=>$value]);
            return ['edit_version'=>hash('sha256',$value)];
        });
    }

    public function setup()
    {
        return $this->respond(static function () {
            $channels=[];
            foreach (Db::name(self::CHANNEL)->order('id','asc')->select() as $row) {
                $channels[]=['id'=>(int)$row['id'],'name'=>$row['name'],'enabled'=>(int)$row['enabled'],
                    'kind'=>$row['kind'],'edit_version'=>self::editVersion($row),'fields'=>array_keys(\addon\six_notify\logic\Vault::open($row['config']))];
            }
            $rules=Db::name(self::RULE)->column('*','event');
            $events=[];
            foreach (\addon\six_notify\logic\Events::DEFINITIONS as $key=>$definition) {
                $event=\addon\six_notify\logic\Events::describe($key);
                $events[]=$event+['available'=>\addon\six_notify\logic\Events::available($key),
                    'channels_version'=>hash('sha256',$rules[$key]['channel_ids']??'[]'),
                    'template_version'=>hash('sha256',$rules[$key]['template']??''),
                    'channel_ids'=>json_decode($rules[$key]['channel_ids']??'[]',true),
                    'template'=>($rules[$key]['template']??'')?:$event['default_template']];
            }
            return compact('channels','events');
        });
    }

    public function channel()
    {
        return $this->respond(static function ($p) {
            $name=trim($p['name']??'');
            $kind=$p['kind']??'';
            $id=(int)($p['id']??0);
            $enabled=$p['enabled']??null;
            if ($name==='' || mb_strlen($name)>64 || !in_array($enabled,[1,0,'1','0'],true)) {
                throw new InvalidArgumentException('请检查渠道名称与启用状态');
            }
            $input=$p['config']??[];
            if (!is_array($input)) throw new InvalidArgumentException('配置格式错误');
            $cfg=[];
            foreach (['url','secret','token','chat_id','app_key','app_secret','conversation_id','robot_code'] as $key) {
                if (!isset($input[$key]) || $input[$key]==='') continue;
                if (!is_string($input[$key]) || strlen($input[$key])>2048 || preg_match('/[\x00-\x1f]/',$input[$key])) {
                    throw new InvalidArgumentException('配置字段格式错误');
                }
                $cfg[$key]=trim($input[$key]);
            }
            if (Db::name(self::CHANNEL)->where('name',$name)->where('id','<>',$id)->find()) {
                throw new InvalidArgumentException('渠道名称已存在');
            }
            return Db::transaction(static function () use ($id,$p,$name,$kind,$enabled,$cfg) {
                $old=$id?self::checkChannel($p):null;
                if ($id && (!$old || $old['kind']!==$kind)) throw new InvalidArgumentException('请重新选择渠道');
                $before=$old?\addon\six_notify\logic\Vault::open($old['config']):[];
                if ($kind==='dingtalk' && ((isset($cfg['url']) && !isset($before['url'])) ||
                    (isset($cfg['app_key']) && isset($before['url'])))) $before=[];
                $merged=array_replace($before,$cfg);
                \addon\six_notify\logic\Transport::validate($kind,$merged);
                $record=compact('name','kind','enabled')+['config'=>\addon\six_notify\logic\Vault::seal($merged)];
                if (!$id) return ['id'=>(int)Db::name(self::CHANNEL)->insertGetId($record)];
                // Renaming a target does not invalidate pending work. Changing credentials or
                // disabling a channel must never redirect a queued message.
                $record['revision']=$old['revision']+(int)($merged!==$before || (int)$enabled!==(int)$old['enabled']);
                if (!$cfg && $name===$old['name'] && $record['revision']===(int)$old['revision']) return compact('id');
                if (!Db::name(self::CHANNEL)->where('id',$id)->where('revision',$old['revision'])->update($record)) {
                    throw new InvalidArgumentException('渠道已更新，请刷新后重试');
                }
                return compact('id');
            });
        });
    }

    public function remove()
    {
        return $this->respond(static function ($p) {
            $id=(int)($p['id']??0);
            Db::transaction(static function () use ($id,$p) {
                self::checkChannel($p);
                if (!Db::name(self::CHANNEL)->where('id',$id)->delete()) throw new InvalidArgumentException('渠道不存在');
                foreach (Db::name(self::RULE)->lock(true)->select() as $row) {
                    $ids=json_decode($row['channel_ids'],true);
                    if (in_array($id,$ids,true)) Db::name(self::RULE)->where('event',$row['event'])
                        ->update(['channel_ids'=>json_encode(array_values(array_diff($ids,[$id])))]);
                }
            });
        });
    }

    public function rule()
    {
        return $this->respond(static function ($p) {
            $event=$p['event']??'';
            $ids=$p['channel_ids']??null;
            if (!\addon\six_notify\logic\Events::available($event) || !is_array($ids)) throw new InvalidArgumentException('请检查事件及接收渠道');
            $ids=array_values(array_unique(array_map('intval',$ids)));
            if ($ids && Db::name(self::CHANNEL)->whereIn('id',$ids)->count()!==count($ids)) {
                throw new InvalidArgumentException('接收渠道不存在，请刷新后重试');
            }
            return self::updateRule($event,'channel_ids',json_encode($ids),$p);
        });
    }

    public function template()
    {
        return $this->respond(static function ($p) {
            $event=\addon\six_notify\logic\Events::describe($p['event']??'');
            $template=trim($p['template']??'');
            \addon\six_notify\logic\Events::render($template,$event['variables']);
            return self::updateRule($event['key'],'template',$template,$p);
        });
    }

    public function test()
    {
        return $this->respond(static function ($p) {
            $channel=Db::name(self::CHANNEL)->where('id',(int)($p['id']??0))->where('enabled',1)->find();
            if (!$channel) throw new InvalidArgumentException('请选择已启用的渠道');
            $key=$p['event']??'';
            $sample='【测试】全渠道消息通知 · '.date('Y-m-d H:i:s');
            if ($key!=='') {
                $event=\addon\six_notify\logic\Events::describe($key);
                $sample='【测试】'.\addon\six_notify\logic\Events::render($p['template']??$event['default_template'],$event['variables']);
            }
            \addon\six_notify\logic\Delivery::enqueue($key?:'test',$channel,bin2hex(random_bytes(16)),compact('sample'));
        });
    }

    public function logs()
    {
        return $this->respond(static function ($p) {
            $q=Db::name(\addon\six_notify\logic\Delivery::TABLE);
            foreach (['event','channel_id','status'] as $field) {
                if (!empty($p[$field]) && is_scalar($p[$field])) $q->where($field,(string)$p[$field]);
            }
            $count=(clone $q)->count();
            $list=$q->field('id,uuid,event,is_test,channel_name,status,message,attempts,create_time,last_time')
                ->order('id','desc')->page(max(1,(int)($p['page']??1)),max(1,min(100,(int)($p['limit']??20))))->select()->toArray();
            foreach ($list as &$row) {
                $row['label']=($row['is_test']?'[测试] ':'').(\addon\six_notify\logic\Events::DEFINITIONS[$row['event']][1]??'渠道连接');
                $row['can_retry']=$row['status']==='failed';
            }
            return compact('list','count');
        });
    }

    public function retry()
    {
        return $this->respond(static function ($p) { \addon\six_notify\logic\Delivery::retry((int)($p['id']??0)); });
    }
}

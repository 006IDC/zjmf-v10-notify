<?php
namespace addon\six_notify;


class SixNotify extends \app\common\lib\Plugin
{
    public $info=[
        'name'=>'SixNotify','title'=>'全渠道消息通知','author'=>'006IDC','version'=>'1.1.2',
        'description'=>'按事件向内部接收渠道发送通知。卸载清空本插件渠道、规则和发送记录。'
    ];

    public function install()
    {
        if (PHP_VERSION_ID<70300 || !extension_loaded('curl') || !extension_loaded('openssl')) {
            throw new \RuntimeException('需要 PHP 7.3 以上及 cURL、OpenSSL 扩展');
        }
        \addon\six_notify\logic\Schema::install();
        return true;
    }
    public function upgrade() { return $this->install(); }
    public function uninstall() { \addon\six_notify\logic\Schema::uninstall(); return true; }

    // Lifecycle hooks serve staff only. Customer delivery preferences and native
    // email/SMS continue to be handled by V10.
    public function afterClientRegister($p) { $this->observe('client_register',$p['id']??0); }
    public function afterOrderCreate($p) { $this->observe('order_create',$p['id']??0); }
    public function afterHostCreateSuccess($p) { $this->observe('host_active',$p['id']??0); }
    public function afterHostCreateFail($p) { $this->observe('host_create_fail',$p['id']??0); }
    public function afterHostSuspendSuccess($p) { $this->observe('host_suspend',$p['id']??0); }
    public function afterHostUnsuspendSuccess($p) { $this->observe('host_unsuspend',$p['id']??0); }
    public function afterHostTerminateSuccess($p) { $this->observe('host_terminate',$p['id']??0); }
    public function afterHostDelete($p) { $this->observe('host_delete',$p['id']??0); }

    public function systemNotice($p)
    {
        $key=$p['name']??'';
        if (!in_array($key,\addon\six_notify\logic\Events::NOTICES,true)) return;
        if (isset($p['notice_type']) && !in_array('six_notify',(array)$p['notice_type'],true)) return;
        $data=$p['task_data']??[];
        $field=\addon\six_notify\logic\Events::DEFINITIONS[$key][2];
        $this->observe($key,$data[$field]??$data['template_param'][$field]??'', $field==='ticket_num'?$data:[]);
    }

    private function observe($key,$id,array $notice=[]): void
    {
        try {
            if (is_scalar($id) && $id && preg_match('/^[A-Za-z0-9_-]{1,80}$/D',(string)$id)) {
                \addon\six_notify\logic\Delivery::capture($key,(string)$id,$notice);
            }
        } catch (\Throwable $e) {
            error_log('SixNotify: capture failed for '.$key);
        }
    }

    public function taskRun($p)
    {
        if (($p['type']??'')!==\addon\six_notify\logic\Delivery::TYPE) return;
        try {
            $data=$p['task_data']??[];
            if (is_string($data)) $data=json_decode($data,true);
            return \addon\six_notify\logic\Delivery::run((string)($data['uuid']??''));
        } catch (\Throwable $e) {
            return 'Failed';
        }
    }

    public function minuteCron($p)
    {
        try { \addon\six_notify\logic\Delivery::maintain(); }
        catch (\Throwable $e) { error_log('SixNotify: maintenance failed'); }
    }
}

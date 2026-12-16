<?php
$permission=static function ($key,$title,$methods,$url='') {
    return ['title'=>$key,'url'=>$url,'description'=>$title,'auth_rule'=>array_map(static function ($method) {
        return 'addon\\six_notify\\controller\\AdminController::'.$method;
    },$methods)];
};
return [[
    'title'=>'auth_six_notify_group','url'=>'','parent'=>'','description'=>'全渠道消息通知',
    'child'=>[
        $permission('auth_six_notify','查看通知配置',['setup'],'index'),
        $permission('auth_six_notify_manage','管理渠道、规则、模板及试发',['channel','remove','rule','template','test']),
        $permission('auth_six_notify_logs','查看发送记录',['logs']),
        $permission('auth_six_notify_retry','重发失败通知',['retry']),
    ],
]];

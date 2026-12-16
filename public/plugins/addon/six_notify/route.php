<?php
use app\http\middleware\{CheckAdmin,ParamFilter};
use think\facade\Route;

Route::group(DIR_ADMIN.'/v1',static function () {
    foreach (['setup','logs','channel','remove','test','rule','template','retry'] as $action) {
        $method=in_array($action,['setup','logs'],true)?'get':'post';
        Route::{$method}('six_notify/'.$action,'\\addon\\six_notify\\controller\\AdminController@'.$action)
            ->append(['_plugin'=>'six_notify','_controller'=>'admin','_action'=>$action]);
    }
})->middleware([ParamFilter::class,CheckAdmin::class]);
return 1;

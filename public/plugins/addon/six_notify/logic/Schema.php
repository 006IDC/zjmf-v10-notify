<?php
namespace addon\six_notify\logic;

use think\facade\Db;

final class Schema
{
    private const TABLES = [
        'channel' => "id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(64) NOT NULL UNIQUE, kind VARCHAR(16) NOT NULL, enabled TINYINT NOT NULL,
            config TEXT NOT NULL, revision INT UNSIGNED NOT NULL DEFAULT 1",
        'rule' => "event VARCHAR(64) PRIMARY KEY, channel_ids TEXT NOT NULL, template TEXT NOT NULL",
        'transition' => "host_id BIGINT UNSIGNED PRIMARY KEY, event VARCHAR(64) NOT NULL,
            occurrence CHAR(32) NOT NULL, observed INT UNSIGNED NOT NULL, KEY age(observed)",
        'delivery' => "id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, uuid CHAR(32) NOT NULL UNIQUE,
            dedup CHAR(64) NOT NULL UNIQUE, event VARCHAR(64) NOT NULL, channel_id INT UNSIGNED NOT NULL,
            revision INT UNSIGNED NOT NULL, channel_name VARCHAR(64) NOT NULL,
            is_test TINYINT NOT NULL, payload TEXT NOT NULL, status VARCHAR(16) NOT NULL,
            message VARCHAR(200) NOT NULL, attempts INT UNSIGNED NOT NULL DEFAULT 0,
            create_time INT UNSIGNED NOT NULL, last_time INT UNSIGNED NOT NULL, due INT UNSIGNED NOT NULL,
            KEY waiting(status,due), KEY channel(channel_id,id), KEY action(event,id), KEY age(create_time)"
    ];

    public static function install(): void
    {
        foreach (self::TABLES as $name => $fields) {
            $table = Db::name('addon_six_notify_'.$name)->getTable();
            Db::execute("CREATE TABLE IF NOT EXISTS {$table} ({$fields}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        foreach (array_keys(Events::DEFINITIONS) as $event) {
            if (!Db::name('addon_six_notify_rule')->where('event',$event)->find()) {
                Db::name('addon_six_notify_rule')->insert(['event'=>$event,'channel_ids'=>'[]','template'=>'']);
            }
        }
    }

    public static function uninstall(): void
    {
        foreach (array_reverse(array_keys(self::TABLES)) as $name) {
            $table = Db::name('addon_six_notify_'.$name)->getTable();
            Db::execute("DROP TABLE IF EXISTS {$table}");
        }
    }
}

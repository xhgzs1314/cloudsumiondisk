<?php
/**
 * 站点运行配置（P2 A-02/A-06 集中到 private/，Web 根外）
 * 所有修改走 SettingsService / config_writer 结构化写入，禁止拼接 PHP 源码。
 */
return [
    'redis_pz' => [
        'host' => '127.0.0.1',
        'port' => 6379,
        'password' => 'yhredis1',
    ],
    'setting_mail_array' => [
        'smtp_host' => 'smtp.qq.com',
        'smtp_port' => 465,
        'smtp_secure' => 'ssl',
        'smtp_user' => '',
        'smtp_pass' => '',
    ],
    'mail_imaps' => [
        'imap_host' => '{imap.qq.com:993/imap/ssl}',
    ],
    'rainyun_oss' => [
        'access_key_id' => '',
        'access_key_secret' => '',
        'bucket' => '',
        'endpoint' => 'https://cn-sy1.rains3.com/',
        'region' => 'rainyun',
    ],
    'setting_regist' => [
        'capacity' => '0.1',
        'rate' => '0.5',
    ],
    'website_array' => [
        'admin' => 'admin',
        'quascode' => '',
        'notlogined' => 5,
        'notlogined2' => 5,
    ],
    'payment' => [
        // 易支付配置（与历史 pay-api/yzf/setting.php 相同：pay_key 加密后的密文）
        'site' => 'pQxoxSBRm0s',
        'pid' => 'pQxoxSBRm0s',
        'key' => 'pQxoxSBRm0s',
    ],
    'speed_download_arr' => [
        'a' => 102400,
        'b' => 256000,
        'c' => 512000,
        'd' => 768000,
        'e' => 1224000,
        'f' => 1536000,
        'g' => 1836000,
    ],
    // 运行监控与告警阈值（Q-04；MonitorService::DEFAULTS 为缺省值，webhook 可用 CSD_ALERT_WEBHOOK 覆盖）
    'monitor' => [
        'window_minutes' => 5,
        'http_5xx_min' => 3,
        'http_5xx_rate' => 0.05,
        'http_5xx_min_requests' => 20,
        'php_fatal_min' => 1,
        'php_warning_min' => 20,
        'php_error_rate' => 0.05,
        'php_rate_min_requests' => 20,
        'queue_ready_max' => 100,
        'queue_delayed_max' => 200,
        'queue_dead_max' => 0,
        'pay_notify_fail_min' => 1,
        'alert_cooldown_sec' => 300,
        'alert_webhook' => '',
    ],
];

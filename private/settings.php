<?php
/**
 * 站点运行配置
 */
return array (
  'redis_pz' => 
  array (
    'host' => '127.0.0.1',
    'port' => 6379,
    'password' => 'yhredis1',
  ),
  'setting_mail_array' => 
  array (
    'smtp_host' => 'smtp.qq.com',
    'smtp_port' => 465,
    'smtp_secure' => 'ssl',
    'smtp_user' => '',
    'smtp_pass' => '',
  ),
  'mail_imaps' => 
  array (
    'imap_host' => '{imap.qq.com:993/imap/ssl}',
  ),
  'rainyun_oss' => 
  array (
    'access_key_id' => '2VA6MFXYEAP1IBVPMD7Z',
    'access_key_secret' => 'UzaWTSL5D1A9GsWR9Gbtcb4eX6S5Oxv65wHTqTa8',
    'bucket' => 'yhsnd',
    'endpoint' => 'https://cn-nb2.rains3.com/',
    'region' => 'rainyun',
  ),
  'setting_regist' => 
  array (
    'capacity' => '0.1',
    'rate' => '0.5',
  ),
  'website_array' => 
  array (
    'admin' => 'admin',
    'quascode' => '',
    'notlogined' => 5,
    'notlogined2' => 5,
  ),
  'payment' => 
  array (
    'site' => 'pQxoxSBRm0s',
    'pid' => 'pQxoxSBRm0s',
    'key' => 'pQxoxSBRm0s',
  ),
  'speed_download_arr' => 
  array (
    'a' => 102400,
    'b' => 256000,
    'c' => 512000,
    'd' => 768000,
    'e' => 1224000,
    'f' => 1536000,
    'g' => 1836000,
  ),
  'monitor' => 
  array (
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
  ),
  'upload_limit' => 
  array (
    'max_mb' => 200,
  ),
  'storage_priority' => 
  array (
    'priority' => 'oss',
  ),
);

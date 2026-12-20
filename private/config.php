<?php
/**
 * 集中密钥与运行配置（P0 S-08 / P2 A-02）
 *
 * 生产部署请用环境变量覆盖下列默认值，切勿把真实密钥写进版本库。
 * 默认值仅为兼容历史加密数据（用户 id 等曾以 app_key 加密后存入文件/URL）。
 * app_keys 数组可放置轮换期间的旧密钥用于兼容解密；实际轮换需评估历史数据后单独执行。
 */
return [
    'app_key'   => 'yhsdylpo9342',
    'api_token' => 'yhalpomxhys0183',
    'pay_key'   => 'xhpayencrypt',
    'redis' => [
        'host'     => '127.0.0.1',
        'port'     => 6379,
        'password' => 'yhredis1',
    ],
    // 可选：轮换期间保留旧密钥用于解密，命中旧密钥后按需重加密
    'app_keys' => [],
    'security' => [
        // 测试 / 本地环境可设为 true，生产保持 false
        'allow_preview_harness' => false,
    ],
    'logs' => [
        'dir' => __DIR__ . '/logs',
    ],
    'env' => 'prod',
];

<?php
/**
 * 数据库连接配置（P2 A-02/A-12 集中配置，位于 Web 根外）
 * 环境变量 CLOUD_DB_HOST / CLOUD_DB_USER / CLOUD_DB_PASS / CLOUD_DB_NAME 优先。
 */
return [
    'host' => getenv('CLOUD_DB_HOST') !== false && getenv('CLOUD_DB_HOST') !== '' ? getenv('CLOUD_DB_HOST') : 'localhost',
    'user' => getenv('CLOUD_DB_USER') !== false && getenv('CLOUD_DB_USER') !== '' ? getenv('CLOUD_DB_USER') : '555555',
    'pass' => getenv('CLOUD_DB_PASS') !== false && getenv('CLOUD_DB_PASS') !== '' ? getenv('CLOUD_DB_PASS') : '555555',
    'name' => getenv('CLOUD_DB_NAME') !== false && getenv('CLOUD_DB_NAME') !== '' ? getenv('CLOUD_DB_NAME') : '555555',
];

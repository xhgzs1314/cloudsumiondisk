<?php
/**
 * 测试服务器路由（P2 A-01）：
 *   php -S 127.0.0.1:8123 -t public tests/e2e/router.php
 * 静态资源由内置服务器从 public/ 直接提供；其余请求全部进入 public/index.php 单一入口。
 * 测试预览路由（/tests/e2e/*-preview.php）仅在 CSD_TEST_HARNESS=true 时由前端控制器注册。
 */
$public = dirname(__DIR__, 2) . '/public';
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$uri = '/' . ltrim((string)$uri, '/');
$decodedUri = rawurldecode($uri);
if ($uri !== '/' && is_file($public . $decodedUri)) {
    return false;
}
define('CSD_TEST_HARNESS', true);
require $public . '/index.php';

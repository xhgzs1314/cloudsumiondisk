<?php
/**
 * PHPUnit 引导（P2 A-10）
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

// 提前开启会话，避免 CLI 测试中输出后再 session_start 触发 headers already sent
if (session_status() !== PHP_SESSION_ACTIVE) {
    \App\Support\Session::start();
}

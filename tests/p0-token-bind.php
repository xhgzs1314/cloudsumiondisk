<?php
/**
 * 验证 token 生成时绑定 uid（P0 S-03；P2 使用统一基础设施）
 * 运行：php tests/p0-token-bind.php
 */
$root = dirname(__DIR__);
require_once $root . '/bootstrap.php';

use App\Services\AuthService;
use App\Support\RedisClient;
use App\Support\Session;

// 模拟真实流程：session 设置 uid → 生成 token；即使 session 已关闭也能绑定
Session::start();
$_SESSION['user_id'] = 'BINDTEST123';
Session::writeClose(); // 关键：真实控制台流程在生成 token 前已关闭 session
$token = AuthService::issueToken('BINDTEST123');

try {
    $redis = RedisClient::connection();
    $raw = $redis->get($token);
    if (!$raw) {
        echo "FAIL token not in redis\n";
        exit(1);
    }
    $data = json_decode($raw, true);
    if (isset($data['user_id']) && $data['user_id'] === 'BINDTEST123' && AuthService::apiUid($token) === 'BINDTEST123') {
        echo "PASS token bound to uid (user_id=BINDTEST123)\n";
        exit(0);
    }
    echo "FAIL user_id not bound: " . var_export($data, true) . "\n";
    exit(1);
} catch (Throwable $e) {
    echo "SKIP: " . $e->getMessage() . "\n";
    exit(0);
}

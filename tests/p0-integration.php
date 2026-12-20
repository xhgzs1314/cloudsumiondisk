<?php
/**
 * P0 集成验证（依赖 Redis/DB；P2 迁移到 App\* 基础设施）
 * 运行：php tests/p0-integration.php
 */
$root = dirname(__DIR__);
require_once $root . '/bootstrap.php';

use App\Services\AuthService;
use App\Support\ConfigWriter;
use App\Support\RedisClient;

$pass = 0;
$fail = 0;
function check($name, $cond)
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS $name\n";
    } else {
        $fail++;
        echo "FAIL $name\n";
    }
}

try {
    $redis = RedisClient::connection();
    check('redis connect', $redis->ping() === true || $redis->ping() === '+PONG');
} catch (Throwable $e) {
    echo "SKIP redis tests: " . $e->getMessage() . "\n";
    echo "\nTOTAL=$pass PASS=$pass FAIL=$fail (redis skipped)\n";
    exit(0);
}

// S-03: token 身份绑定 —— 未绑定 uid 的 token 必须被拒绝
$plainToken = 'test_token_' . bin2hex(random_bytes(4));
$redis->setex($plainToken, 60, json_encode(['token' => $plainToken, 'timestamp' => time() + 60, 'user_id' => '']));
check('token without uid rejected', AuthService::apiUid($plainToken) === null);

// S-03: 绑定 uid 的 token 返回正确 uid
$boundToken = 'test_token_' . bin2hex(random_bytes(4));
$redis->setex($boundToken, 60, json_encode(['token' => $boundToken, 'timestamp' => time() + 60, 'user_id' => 'USER_A']));
check('token with uid resolved', AuthService::apiUid($boundToken) === 'USER_A');

// S-03: 过期 token 被拒绝
$expired = 'test_token_' . bin2hex(random_bytes(4));
$redis->setex($expired, 60, json_encode(['token' => $expired, 'timestamp' => time() - 1, 'user_id' => 'USER_A']));
check('expired token rejected', AuthService::apiUid($expired) === null);

// S-09: 配置写入注入防护 —— var_export 转义引号
$tmp = tempnam(sys_get_temp_dir(), 'cfg');
file_put_contents($tmp, "<?php\n\$testarr = array(\n  'k' => 'old',\n);\n");
$payload = "x'; system('echo pwned'); //";
$ok = ConfigWriter::updateArray($tmp, 'testarr', ['k' => $payload]);
$written = file_get_contents($tmp);
check('config_write returns true', $ok === true);
check('config_write no raw injection', strpos($written, "system('echo pwned'); //") === false || strpos($written, "\\'") !== false);
$writtenContent = file_get_contents($tmp);
check('config_write escapes quotes', strpos($writtenContent, "\\'") !== false);
$reloaded = (static function () use ($tmp) {
    include $tmp;
    return $testarr ?? null;
})();
check('config_write reloads payload as plain string', is_array($reloaded) && ($reloaded['k'] ?? null) === $payload);
unlink($tmp);

echo "\nTOTAL=" . ($pass + $fail) . " PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);

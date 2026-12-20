<?php
/**
 * P0 止血定向验证（纯逻辑，不依赖 DB/Redis；P2 已迁移到 App\Support 命名空间）
 * 运行：php tests/p0-verify.php
 */
$root = dirname(__DIR__);
require_once $root . '/bootstrap.php';

use App\Support\Challenge;
use App\Support\Config;
use App\Support\Password;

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

// S-01: 算式安全计算
check('arith 1+2*3=7', Challenge::evalSafe('1 + 2 * 3') === 7);
check('arith 10-3-2=5', Challenge::evalSafe('10 - 3 - 2') === 5);
check('arith 8/2=4', Challenge::evalSafe('8 / 2') === 4);
check('arith reject injection', Challenge::evalSafe('1;system(id)') === null);
check('arith reject phpinfo', Challenge::evalSafe('phpinfo()') === null);
check('arith reject parens', Challenge::evalSafe('(1+2)*3') === null);
check('arith reject div zero', Challenge::evalSafe('1 / 0') === null);
check('arith reject letters', Challenge::evalSafe('1+abc') === null);

// S-01: HMAC 签名
$sig = Challenge::sign('1 + 2', 3);
check('sign correct', Challenge::verify('1 + 2', '3', $sig) === true);
check('sign wrong answer', Challenge::verify('1 + 2', '4', $sig) === false);
check('sign tampered expr', Challenge::verify('1 + 3', '4', $sig) === false);
check('sign tampered sig', Challenge::verify('1 + 2', '3', 'deadbeef') === false);

// S-07: 密码哈希
$hash = Password::hash('secret123');
check('hash not plaintext', $hash !== 'secret123' && strpos($hash, '$2y$') === 0);
check('verify bcrypt', Password::verify('secret123', $hash) === true);
check('verify wrong', Password::verify('wrong', $hash) === false);
check('verify legacy md5', Password::verify('secret123', md5('secret123')) === true);
check('verify legacy plaintext', Password::verify('secret123', 'secret123') === true);

// S-08: 配置读取（环境变量可覆盖，未设置时兼容历史密钥）
if (getenv('CLOUD_APP_KEY') === false) {
    check('config app_key', Config::get('app_key') === 'yhsdylpo9342');
} else {
    check('config app_key', Config::get('app_key') === getenv('CLOUD_APP_KEY'));
}
if (getenv('CLOUD_PAY_KEY') === false) {
    check('config pay_key', Config::get('pay_key') === 'xhpayencrypt');
} else {
    check('config pay_key', Config::get('pay_key') === getenv('CLOUD_PAY_KEY'));
}

echo "\nTOTAL=" . ($pass + $fail) . " PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);

<?php
/**
 * 多匙（MultiKey）V1 独立见证签名服务（K-08，MK-SPEC §5.5）
 *
 * 独立信任域进程：仅持有 sk_B，仅暴露 POST /sign（file_id, ch, n, S → B_token）。
 * 与主网盘应用分进程部署；sk_B 只来自独立密钥库/环境变量，绝不入库、不进主应用内存。
 *
 * 启动示例（PowerShell）：
 *   $env:CSD_MK_WITNESS_SK_FILE='e:\path\to\sk_b.key'
 *   php -S 127.0.0.1:8130 bin/mk-witnessd.php
 * 或：
 *   $env:CSD_MK_WITNESS_SK_B='<b64url sk_b>'
 *   php -S 127.0.0.1:8130 bin/mk-witnessd.php
 * 可选共享令牌：$env:CSD_MK_WITNESS_TOKEN='...'（客户端以 X-MK-Witness-Token 头携带）
 *
 * 私钥文件格式：纯 base64url(sk_b) 一行，或 JSON {"sk_b":"..."}（内容绝不打印到日志）。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/bootstrap.php';

use App\Support\MultiKeyCrypto;

if (PHP_SAPI !== 'cli-server') {
    echo "MultiKey witness signing service (separate trust domain; holds sk_B only)\n";
    echo "Start with: php -S 127.0.0.1:8130 bin/mk-witnessd.php\n";
    echo "Key source: env CSD_MK_WITNESS_SK_B or CSD_MK_WITNESS_SK_FILE (default private/mk-witness/sk_b.key)\n";
    exit(0);
}

/**
 * 仅在本进程内读取 sk_B；不写入任何日志或响应。
 * @return array{sk:string,pk:string,kid:string}|null
 */
function witness_load_key(): ?array
{
    $raw = '';
    $env = getenv('CSD_MK_WITNESS_SK_B');
    if ($env !== false && trim((string)$env) !== '') {
        $raw = trim((string)$env);
    } else {
        $file = getenv('CSD_MK_WITNESS_SK_FILE');
        if ($file === false || trim((string)$file) === '') {
            $file = dirname(__DIR__) . '/private/mk-witness/sk_b.key';
        }
        if (!is_file((string)$file)) {
            return null;
        }
        $raw = trim((string)@file_get_contents((string)$file));
    }
    if ($raw === '') {
        return null;
    }
    if (str_starts_with($raw, '{')) {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_string($decoded['sk_b'] ?? null)) {
            return null;
        }
        $raw = trim($decoded['sk_b']);
    }
    $sk = MultiKeyCrypto::b64urlDecode($raw);
    if ($sk === null || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        return null;
    }
    if (function_exists('sodium_crypto_sign_publickey_from_secretkey')) {
        $pk = sodium_crypto_sign_publickey_from_secretkey($sk);
    } else {
        $pk = substr($sk, -SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
    }
    if (strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        return null;
    }
    return ['sk' => $sk, 'pk' => $pk, 'kid' => MultiKeyCrypto::kidOf($pk, 'B')];
}

function witness_reply(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
if ($path === '/health' && $method === 'GET') {
    witness_reply(200, ['success' => true, 'service' => 'multi-key-witness']);
}
if ($path !== '/sign' || $method !== 'POST') {
    witness_reply(404, ['success' => false, 'message' => 'not found']);
}

$expectedToken = trim((string)(getenv('CSD_MK_WITNESS_TOKEN') ?: ''));
if ($expectedToken !== '') {
    $given = trim((string)($_SERVER['HTTP_X_MK_WITNESS_TOKEN'] ?? ''));
    if ($given === '' || !hash_equals($expectedToken, $given)) {
        witness_reply(403, ['success' => false, 'message' => 'forbidden']);
    }
}

$key = witness_load_key();
if ($key === null) {
    witness_reply(500, ['success' => false, 'message' => 'witness key not configured']);
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    witness_reply(400, ['success' => false, 'message' => 'invalid json']);
}
$fileId = is_string($input['file_id'] ?? null) ? trim($input['file_id']) : '';
$ch = is_string($input['ch'] ?? null) ? trim($input['ch']) : '';
$n = is_string($input['n'] ?? null) ? trim($input['n']) : '';
$S = is_string($input['S'] ?? null) ? trim($input['S']) : '';
$nRaw = MultiKeyCrypto::b64urlDecode($n);
if ($fileId === '' || strlen($fileId) > 255 || $ch === '' || mb_strlen($ch, 'UTF-8') > 128
    || $nRaw === null || strlen($nRaw) !== 32 || !preg_match('/^[0-9a-f]{64}$/', $S)) {
    witness_reply(400, ['success' => false, 'message' => 'invalid parameters']);
}

$token = [
    'v' => 1,
    'pol_b' => $key['kid'],
    'file_id' => $fileId,
    'ch' => $ch,
    'n' => $n,
    'S' => $S,
    'exp' => time() + MultiKeyCrypto::BTOKEN_TTL,
];
$sig = MultiKeyCrypto::signDetached(MultiKeyCrypto::canonical($token), $key['sk']);
$token['sig_b'] = MultiKeyCrypto::b64urlEncode($sig);
witness_reply(200, ['success' => true, 'B_token' => $token]);

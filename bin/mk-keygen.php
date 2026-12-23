<?php
/**
 * 多匙（MultiKey）V1 开发者侧工具（K-08，MK-SPEC §5.5）
 *
 * 仅本地 CLI 运行，非 Web 入口；所有私钥只输出到标准输出，绝不写入服务器配置/数据库/日志。
 *
 * 用法：
 *   php bin/mk-keygen.php keygen [--role=A|B]
 *   php bin/mk-keygen.php channel
 *   php bin/mk-keygen.php cert --sk-a=<b64url> --pk-a=<b64url> --pk-c=<b64url>
 *        --channel=<channel_id> --file=<raw file_id> [--days=30] [--nbf=unix] [--exp=unix]
 *        [--max-bytes=0] [--weak-ip=<8hex>] [--weak-ua=<8hex>]
 *
 * 说明：
 *  - keygen --role=A 生成规则根 sk_A/pk_A（开发者自持）；--role=B 生成独立见证根 sk_B/pk_B
 *    （sk_B 交由独立见证签名服务 bin/mk-witnessd.php 保管，绝不进客户端/数据库/主应用）。
 *  - channel 生成渠道密钥对 sk_c/pk_c（多个渠道 = 多匙，sk_c 随客户端发布）。
 *  - cert 用 sk_A 离线预签 A_attest（不含任何会话量），绑定一个渠道公钥 pk_c 与文件 file_id。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/bootstrap.php';

use App\Support\MultiKeyCrypto;

function mkOut(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

function mkErr(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

/** @return array<string,string> */
function mkArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 2) as $arg) {
        if (str_starts_with($arg, '--')) {
            $pos = strpos($arg, '=');
            if ($pos === false) {
                $out[substr($arg, 2)] = '1';
            } else {
                $out[substr($arg, 2, $pos - 2)] = substr($arg, $pos + 1);
            }
        }
    }
    return $out;
}

$cmd = $argv[1] ?? 'help';
$args = mkArgs($argv);

if (!function_exists('sodium_crypto_sign_keypair')) {
    mkErr('sodium Ed25519 is not available in this PHP runtime');
}

if ($cmd === 'keygen') {
    $role = strtoupper((string)($args['role'] ?? 'A')) === 'B' ? 'B' : 'A';
    // 本机 PHP 8.0 sodium_crypto_sign_keypair() 返回 96 字节串：前 64B 私钥(seed||pk) + 后 32B 公钥
    $pair = sodium_crypto_sign_keypair();
    if (!is_string($pair) || strlen($pair) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES + SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        mkErr('sodium_crypto_sign_keypair returned unexpected format');
    }
    $sk = substr($pair, 0, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
    $pk = substr($pair, -SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
    $pkB64 = MultiKeyCrypto::b64urlEncode($pk);
    $skB64 = MultiKeyCrypto::b64urlEncode($sk);
    $kid = MultiKeyCrypto::kidOf($pk, $role);
    if ($role === 'B') {
        mkOut(['role' => 'B', 'kid_b' => $kid, 'pk_b' => $pkB64, 'sk_b' => $skB64]);
    } else {
        mkOut(['role' => 'A', 'kid_a' => $kid, 'pk_a' => $pkB64, 'sk_a' => $skB64]);
    }
    exit(0);
}

if ($cmd === 'channel') {
    $pair = sodium_crypto_sign_keypair();
    if (!is_string($pair) || strlen($pair) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES + SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        mkErr('sodium_crypto_sign_keypair returned unexpected format');
    }
    $sk = substr($pair, 0, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
    $pk = substr($pair, -SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
    mkOut([
        'pk_c' => MultiKeyCrypto::b64urlEncode($pk),
        'sk_c' => MultiKeyCrypto::b64urlEncode($sk),
    ]);
    exit(0);
}

if ($cmd === 'cert') {
    $skAB64 = trim((string)($args['sk-a'] ?? ''));
    $pkAB64 = trim((string)($args['pk-a'] ?? ''));
    $pkCB64 = trim((string)($args['pk-c'] ?? ''));
    $channel = trim((string)($args['channel'] ?? ''));
    $fileId = trim((string)($args['file'] ?? ''));
    if ($skAB64 === '' || $pkAB64 === '' || $pkCB64 === '' || $channel === '' || $fileId === '') {
        mkErr('cert requires --sk-a --pk-a --pk-c --channel --file');
    }
    if (mb_strlen($channel, 'UTF-8') > 128 || strlen($fileId) > 255) {
        mkErr('channel or file id too long');
    }
    $skA = MultiKeyCrypto::b64urlDecode($skAB64);
    $pkA = MultiKeyCrypto::b64urlDecode($pkAB64);
    $pkC = MultiKeyCrypto::b64urlDecode($pkCB64);
    if ($skA === null || strlen($skA) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        mkErr('invalid --sk-a (expect base64url 64-byte Ed25519 secret key)');
    }
    if ($pkA === null || strlen($pkA) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        mkErr('invalid --pk-a (expect base64url 32-byte Ed25519 public key)');
    }
    if ($pkC === null || strlen($pkC) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        mkErr('invalid --pk-c (expect base64url 32-byte Ed25519 public key)');
    }
    if (!hash_equals(substr($skA, -SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES), $pkA)) {
        mkErr('--pk-a does not match --sk-a');
    }
    $now = time();
    $nbf = isset($args['nbf']) && $args['nbf'] !== '' ? (int)$args['nbf'] : $now;
    $exp = isset($args['exp']) && $args['exp'] !== '' ? (int)$args['exp'] : $nbf + max(1, (int)($args['days'] ?? 30)) * 86400;
    if ($exp <= $nbf) {
        mkErr('exp must be greater than nbf');
    }
    $kidA = MultiKeyCrypto::kidOf($pkA, 'A');
    $algo = MultiKeyCrypto::deriveAlgo($pkA, $fileId, $kidA);
    $caveats = [
        'file_id' => $fileId,
        'max_bytes' => max(0, (int)($args['max-bytes'] ?? 0)),
    ];
    $weakIp = strtolower(trim((string)($args['weak-ip'] ?? '')));
    $weakUa = strtolower(trim((string)($args['weak-ua'] ?? '')));
    if ($weakIp !== '') {
        if (!preg_match('/^[0-9a-f]{8}$/', $weakIp)) {
            mkErr('invalid --weak-ip (expect 8 hex chars)');
        }
        $caveats['weak_ip'] = $weakIp;
    }
    if ($weakUa !== '') {
        if (!preg_match('/^[0-9a-f]{8}$/', $weakUa)) {
            mkErr('invalid --weak-ua (expect 8 hex chars)');
        }
        $caveats['weak_ua'] = $weakUa;
    }
    $cert = [
        'v' => 1,
        'pol_a' => $kidA,
        'ch' => $channel,
        'pk_c' => MultiKeyCrypto::b64urlEncode($pkC),
        'cap' => ['download'],
        'rule_bits' => $algo['rule_bits'],
        'nbf' => $nbf,
        'exp' => $exp,
        'caveats' => $caveats,
    ];
    $sigA = MultiKeyCrypto::signDetached(MultiKeyCrypto::canonical($cert), $skA);
    $cert['sig_a'] = MultiKeyCrypto::b64urlEncode($sigA);
    mkOut($cert);
    exit(0);
}

echo "MultiKey keygen tool (offline; private keys are printed to stdout only)\n";
echo "  php bin/mk-keygen.php keygen [--role=A|B]\n";
echo "  php bin/mk-keygen.php channel\n";
echo "  php bin/mk-keygen.php cert --sk-a=<b64url> --pk-a=<b64url> --pk-c=<b64url> --channel=<id> --file=<raw file_id> [--days=30] [--max-bytes=0] [--weak-ip=<8hex>] [--weak-ua=<8hex>]\n";
exit(0);

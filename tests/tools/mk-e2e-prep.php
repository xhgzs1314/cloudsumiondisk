<?php
/**
 * 多匙 E2E 测试数据准备/清理工具（K-10 / K-15）
 *
 * 用法：
 *   php tests/tools/mk-e2e-prep.php --prepare --file=MKV1E2E --key=mke2e-xxx --size=98304
 *   php tests/tools/mk-e2e-prep.php --prepare --real --payload=storage/test-tmp/x.bin --file=MKV1E2E --key=mk-e2e-xxx --size=98304
 *   php tests/tools/mk-e2e-prep.php --set-policy --file=MKV1E2E --pk-a=<b64url> --pk-b=<b64url>
 *   php tests/tools/mk-e2e-prep.php --cleanup --file=MKV1E2E [--key=mk-e2e-xxx] [--real]
 *
 * 只操作测试文件行、测试策略与以 mk-e2e- 开头的渠道撤销记录，不触碰其它数据。
 * 真实对象存储模式（--real）读取调用方传入的 CSD_S3_* 环境变量，不打印任何凭据。
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\MultiKeyService;
use App\Storage\S3Storage;
use App\Storage\StorageManager;
use App\Support\Crypto;
use App\Support\Database;
use Aws\S3\S3Client;

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        $pos = strpos($arg, '=');
        if ($pos === false) {
            $opts[substr($arg, 2)] = '1';
        } else {
            $opts[substr($arg, 2, $pos - 2)] = substr($arg, $pos + 1);
        }
    }
}
$fileId = (string)($opts['file'] ?? 'MKV1E2E');
$key = (string)($opts['key'] ?? '');
$size = max(1, (int)($opts['size'] ?? 65536));
$real = isset($opts['real']);
$pdo = Database::pdo();

/** @return S3Client */
function mk_e2e_s3_client(): S3Client
{
    $cfg = StorageManager::s3Config();
    $ca = S3Storage::resolveCaBundle($cfg);
    return new S3Client([
        'version' => 'latest',
        'region' => (string)($cfg['region'] ?? 'rainyun'),
        'endpoint' => rtrim((string)($cfg['endpoint'] ?? ''), '/'),
        'credentials' => [
            'key' => (string)($cfg['access_key_id'] ?? ''),
            'secret' => (string)($cfg['access_key_secret'] ?? ''),
        ],
        'http' => [
            'verify' => $ca ?? true,
            'connect_timeout' => 10,
        ],
        'use_path_style_endpoint' => true,
        'suppress_php_deprecation_warning' => true,
    ]);
}

function mk_e2e_s3_bucket(): string
{
    $cfg = StorageManager::s3Config();
    return (string)($cfg['bucket'] ?? '');
}

if (!empty($opts['set-policy'])) {
    $pkA = (string)($opts['pk-a'] ?? '');
    $pkB = (string)($opts['pk-b'] ?? '');
    $result = MultiKeyService::rotatePolicy($fileId, 'AC2026', $pkA, $pkB);
    echo json_encode([
        'ok' => $result['status'] === 200 && !empty($result['json']['success']),
        'status' => $result['status'],
        'policy' => $result['json']['policy'] ?? null,
        'message' => $result['json']['message'] ?? '',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(($result['status'] === 200 && !empty($result['json']['success'])) ? 0 : 1);
}

if (!empty($opts['cleanup'])) {
    $out = ['ok' => true, 'cleaned' => $fileId, 'object_deleted' => false, 'object_remaining' => false];
    try {
        $pdo->prepare('DELETE FROM `mk_revocations` WHERE `kid_a` IN (SELECT `kid_a` FROM `mk_policies` WHERE `file_id` = ?)')
            ->execute([$fileId]);
        $pdo->prepare("DELETE FROM `mk_revocations` WHERE `channel_id` LIKE 'mk-e2e-%'")->execute();
        $pdo->prepare('DELETE FROM `mk_policies` WHERE `file_id` = ?')->execute([$fileId]);
        $pdo->prepare('DELETE FROM `files` WHERE `id` = ?')->execute([$fileId]);
    } catch (Throwable $e) {
        fwrite(STDERR, 'cleanup db failed: ' . $e->getMessage() . "\n");
        $out['ok'] = false;
    }
    if ($key !== '') {
        if ($real) {
            try {
                $s3 = mk_e2e_s3_client();
                $bucket = mk_e2e_s3_bucket();
                $s3->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
                $head = $s3->headObject(['Bucket' => $bucket, 'Key' => $key]);
                if (!empty($head)) {
                    $out['object_remaining'] = true;
                    $out['ok'] = false;
                } else {
                    $out['object_deleted'] = true;
                }
            } catch (Throwable $e) {
                $code = method_exists($e, 'getStatusCode') ? (int)$e->getStatusCode() : 0;
                if ($code === 404) {
                    $out['object_deleted'] = true;
                    $out['object_remaining'] = false;
                } else {
                    $out['ok'] = false;
                    $out['s3_error'] = $e->getMessage();
                }
            }
        } else {
            $obj = CSD_ROOT . '/storage/test-mock-s3/objects/' . hash('sha256', 'csdtest' . "\0" . $key);
            if (is_file($obj)) {
                @unlink($obj);
                $out['object_deleted'] = !is_file($obj);
            } else {
                $out['object_deleted'] = true;
            }
        }
    }
    try {
        $redis = \App\Support\RedisClient::connection();
        foreach (['csd:mk:*', 'sec:rl:mk_*'] as $pattern) {
            foreach ((array)$redis->keys($pattern) as $k) {
                $redis->del((string)$k);
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit($out['ok'] ? 0 : 1);
}

if (empty($opts['prepare'])) {
    fwrite(STDERR, "usage: --prepare --file=... --key=... [--size=...] [--real --payload=...] | --set-policy --file=... --pk-a=... --pk-b=... | --cleanup --file=... [--key=...] [--real]\n");
    exit(1);
}
if ($key === '') {
    fwrite(STDERR, "--key is required\n");
    exit(1);
}

if ($real) {
    $payloadFile = (string)($opts['payload'] ?? '');
    if ($payloadFile === '' || !is_file($payloadFile)) {
        fwrite(STDERR, "--real requires --payload=<existing file>\n");
        exit(1);
    }
    $payload = (string)file_get_contents($payloadFile);
    if (strlen($payload) !== $size) {
        fwrite(STDERR, 'payload size mismatch: expected ' . $size . ', got ' . strlen($payload) . "\n");
        exit(1);
    }
    try {
        $s3 = mk_e2e_s3_client();
        $s3->putObject([
            'Bucket' => mk_e2e_s3_bucket(),
            'Key' => $key,
            'Body' => $payload,
            'ContentType' => 'application/octet-stream',
        ]);
    } catch (Throwable $e) {
        fwrite(STDERR, 'real s3 upload failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

// 确保演示账号可用于浏览器登录（与 seed.php 一致的演示口令）
$userStmt = $pdo->prepare(
    'INSERT INTO `user` (`id`,`username`,`password`,`bdmail`,`capacity`,`rate`,`rated`,`capacityed`,`vip`,`qddate`)'
    . ' VALUES (?,?,?,?,?,?,?,?,?,?)'
    . ' ON DUPLICATE KEY UPDATE `username` = VALUES(`username`), `password` = VALUES(`password`)'
);
$userStmt->execute(['AC2026', 'archivist', 'demo-only', 'archivist@example.com', 20480, 1024, 786, 4382, '2027-12-31 00:00:00', '2026-12-20']);

$pdo->prepare('DELETE FROM `files` WHERE `id` = ?')->execute([$fileId]);
$ins = $pdo->prepare(
    'INSERT INTO `files` (`id`,`names`,`pwd`,`froms`,`timei`,`asets`,`numd`,`isdic`,`sizes`,`tags`,`hide_in_space`)'
    . ' VALUES (?,?,?,?,?,?,?,?,?,?,?)'
);
$ins->execute([
    $fileId, 'multikey-e2e.bin', 'null', 'AC2026', date('Y-m-d H:i:s'),
    's3::>' . $key, -1, '/', $size / 1048576, '', 0,
]);

echo json_encode([
    'ok' => true,
    'file_id' => $fileId,
    'enc_id' => Crypto::encodeId($fileId),
    'size' => $size,
    'real' => $real,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

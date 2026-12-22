<?php
/**
 * P4 测试数据清理/用户配额快照工具（Q-09/Q-10/Q-08 E2E 用）
 *
 * 用法：
 *   php tests/tools/p4-cleanup.php --prepare --prefix=p4dptl- --state=storage/test-tmp/state.json
 *   php tests/tools/p4-cleanup.php --cleanup --prefix=p4dptl- --restore=storage/test-tmp/state.json
 *   php tests/tools/p4-cleanup.php --prefix=bench- [--quiet]
 *
 * 说明：
 *  - 仅删除 `files.names` 以给定前缀开头、属于 AC2026 的测试文件（含存储对象、对应分享链接）；
 *  - 中止 Redis 中该前缀未完成上传会话的 multipart 并释放配额预占；
 *  - --prepare 清理旧残留后把用户容量/已用流量/VIP 快照写入 state 文件；
 *  - --cleanup --restore 删除文件后精确恢复快照配额（避免多次测试导致配额漂移）。
 * 请在测试服务器相同的环境变量（CSD_S3_* 等）下运行，以便删除 S3/Mock S3 对象。
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\QuotaService;
use App\Services\UploadSessionStore;
use App\Storage\StorageManager;
use App\Support\Database;
use App\Support\RedisClient;

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        $arg = substr($arg, 2);
        $pos = strpos($arg, '=');
        if ($pos === false) {
            $opts[$arg] = '1';
        } else {
            $opts[substr($arg, 0, $pos)] = substr($arg, $pos + 1);
        }
    }
}
$prefix = (string)($opts['prefix'] ?? 'p4dptl-');
$prefix = preg_replace('/[^A-Za-z0-9_.-]/', '', $prefix) ?: 'p4dptl-';
$stateFile = (string)($opts['state'] ?? '');
$restoreFile = (string)($opts['restore'] ?? '');
$prepare = isset($opts['prepare']);
$quiet = isset($opts['quiet']);
$uid = 'AC2026';
$out = [
    'prefix' => $prefix,
    'deleted_files' => 0,
    'deleted_shares' => 0,
    'sessions_cleaned' => 0,
    'aborted_multiparts' => 0,
];

$pdo = Database::pdo();
$userStmt = $pdo->prepare('SELECT `capacityed`, `rated`, `vip` FROM `user` WHERE `id` = ?');
$userStmt->execute([$uid]);
$userBefore = $userStmt->fetch(\PDO::FETCH_ASSOC) ?: null;

// 1) 清理未完成上传会话（Redis）
try {
    $redis = RedisClient::connection();
    foreach ((array)$redis->keys('csd:upload:*') as $key) {
        $raw = $redis->get((string)$key);
        if (!is_string($raw) || $raw === '') {
            continue;
        }
        $session = json_decode($raw, true);
        if (!is_array($session)) {
            continue;
        }
        $name = (string)($session['name'] ?? '');
        if (!str_starts_with($name, $prefix)) {
            continue;
        }
        $uploadKey = (string)($session['upload_key'] ?? '');
        if (($session['driver'] ?? '') === 's3' && !empty($session['multipart_id'])) {
            try {
                StorageManager::s3()->abortMultipart((string)$session['storage_key'], (string)$session['multipart_id']);
                $out['aborted_multiparts']++;
            } catch (\Throwable $e) {
            }
        }
        $sessUid = (string)($session['uid'] ?? '');
        if ($sessUid !== '' && $sessUid !== 'visitor' && $uploadKey !== '') {
            QuotaService::releaseUpload($sessUid, $uploadKey);
        }
        if ($uploadKey !== '') {
            UploadSessionStore::delete($redis, $uploadKey);
            $tmpDir = CSD_STORAGE_PATH . '/uploads/_tmp/' . sha1($uploadKey);
            if (is_dir($tmpDir)) {
                $items = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($items as $item) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
                @rmdir($tmpDir);
            }
        }
        $out['sessions_cleaned']++;
    }
} catch (\Throwable $e) {
    $out['redis_error'] = $e->getMessage();
}

// 2) 删除测试文件记录、存储对象与对应文件分享链接
try {
    $stmt = $pdo->prepare('SELECT `id`, `asets`, `sizes` FROM `files` WHERE `froms` = ? AND `names` LIKE ?');
    $stmt->execute([$uid, $prefix . '%']);
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
    $deletedGb = 0.0;
    $shareFind = $pdo->prepare(
        "SELECT DISTINCT s.id FROM `shares` s LEFT JOIN `share_link_items` i ON i.share_id = s.id"
        . " WHERE (s.resource_type = 'file' AND s.resource_id = ?) OR (i.resource_type = 'file' AND i.resource_id = ?)"
    );
    $itemsDel = $pdo->prepare('DELETE FROM `share_link_items` WHERE `share_id` = ?');
    $shareDel = $pdo->prepare('DELETE FROM `shares` WHERE `id` = ?');
    $delStmt = $pdo->prepare('DELETE FROM `files` WHERE `id` = ?');
    foreach ($rows as $row) {
        StorageManager::deleteRecord((string)$row['asets']);
        $shareFind->execute([(string)$row['id'], (string)$row['id']]);
        foreach ($shareFind->fetchAll(\PDO::FETCH_COLUMN) as $shareId) {
            $itemsDel->execute([(int)$shareId]);
            $shareDel->execute([(int)$shareId]);
            $out['deleted_shares']++;
        }
        $delStmt->execute([(string)$row['id']]);
        $deletedGb += ((float)$row['sizes']) / 1024;
        $out['deleted_files']++;
    }
    // 3) 配额处理：有 restore 快照则精确恢复；否则仅按删除文件大小回退（防止独立运行残留）
    if ($restoreFile !== '' && is_file($restoreFile)) {
        $snap = json_decode((string)file_get_contents($restoreFile), true);
        if (is_array($snap) && isset($snap['capacityed'], $snap['rated'], $snap['vip'])) {
            $pdo->prepare('UPDATE `user` SET `capacityed` = ?, `rated` = ?, `vip` = ? WHERE `id` = ?')
                ->execute([(float)$snap['capacityed'], (float)$snap['rated'], (string)$snap['vip'], $uid]);
            $out['restored'] = true;
            @unlink($restoreFile);
        }
    } elseif ($userBefore !== null && $deletedGb > 0) {
        $pdo->prepare('UPDATE `user` SET `capacityed` = GREATEST(0, `capacityed` - ?) WHERE `id` = ?')
            ->execute([$deletedGb, $uid]);
        $out['capacity_released_gb'] = round($deletedGb, 6);
    }
    // 4) prepare：清理后快照当前用户配额供测试结束精确恢复
    if ($prepare && $stateFile !== '') {
        $dir = dirname($stateFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $userStmt->execute([$uid]);
        $snap = $userStmt->fetch(\PDO::FETCH_ASSOC) ?: ['capacityed' => 0, 'rated' => 0, 'vip' => '1970-01-01 00:00:00'];
        file_put_contents($stateFile, json_encode($snap));
        $out['snapshot'] = $stateFile;
    }
} catch (\Throwable $e) {
    $out['error'] = $e->getMessage();
    fwrite(STDERR, 'p4-cleanup failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

try {
    $redis = RedisClient::connection();
    $redis->del('csd:quota:reserved:' . $uid);
    if (isset($opts['clear-rl'])) {
        $cleared = 0;
        foreach ((array)$redis->keys('sec:rl:*') as $rlKey) {
            $redis->del((string)$rlKey);
            $cleared++;
        }
        $out['cleared_rate_limits'] = $cleared;
    }
} catch (\Throwable $e) {
}

if (!$quiet) {
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
exit(0);

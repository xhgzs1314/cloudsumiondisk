<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Services\QuotaService;
use App\Storage\StorageManager;
use App\Support\RedisClient;

/**
 * 清理超时未完成的上传临时分片（storage/uploads/_tmp）。
 * 第五轮补充：同时回收已超时但仍在 Redis 的上传会话（含直传未 complete 的 multipart），
 * 中止 S3 multipart 并释放配额预占，避免对象存储碎片长期占用容量。
 */
final class CleanupUploadsJob implements JobInterface
{
    public function handle(array $payload): array
    {
        $ttl = max(60, (int)($payload['ttl'] ?? 86400));
        $base = StorageManager::local()->baseDir() . '/_tmp';
        $cutoff = time() - $ttl;
        $removed = 0;
        $dirs = 0;
        if (is_dir($base)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && $file->getMTime() < $cutoff) {
                    if (@unlink($file->getPathname())) {
                        $removed++;
                    }
                } elseif ($file->isDir() && $file->getMTime() < $cutoff) {
                    if (@rmdir($file->getPathname())) {
                        $dirs++;
                    }
                }
            }
        }
        $sessionsCleaned = 0;
        $multipartsAborted = 0;
        try {
            $redis = RedisClient::connection();
            $keys = $redis->keys('csd:upload:*');
            if (is_array($keys)) {
                foreach ($keys as $key) {
                    $key = (string)$key;
                    if (str_starts_with($key, 'csd:upload:lock:')) {
                        continue;
                    }
                    $raw = $redis->get($key);
                    if (!is_string($raw) || $raw === '') {
                        continue;
                    }
                    $session = json_decode($raw, true);
                    if (!is_array($session)) {
                        continue;
                    }
                    $created = (int)($session['created_at'] ?? 0);
                    if ($created > 0 && $created >= $cutoff) {
                        continue;
                    }
                    if (($session['driver'] ?? '') === 's3' && !empty($session['multipart_id']) && !empty($session['storage_key'])) {
                        try {
                            StorageManager::s3()->abortMultipart((string)$session['storage_key'], (string)$session['multipart_id']);
                            $multipartsAborted++;
                        } catch (\Throwable $e) {
                            // best effort
                        }
                    }
                    $uploadKey = (string)($session['upload_key'] ?? '');
                    $uid = (string)($session['uid'] ?? '');
                    if ($uploadKey !== '' && $uid !== '') {
                        QuotaService::releaseUpload($uid, $uploadKey);
                    }
                    $redis->del($key);
                    $sessionsCleaned++;
                }
            }
        } catch (\Throwable $e) {
            \App\Support\Logger::warning('cleanup upload sessions failed: ' . $e->getMessage());
        }
        return [
            'removed' => $removed,
            'dirs' => $dirs,
            'sessions_cleaned' => $sessionsCleaned,
            'multiparts_aborted' => $multipartsAborted,
        ];
    }
}

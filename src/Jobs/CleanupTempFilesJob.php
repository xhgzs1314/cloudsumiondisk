<?php
declare(strict_types=1);

namespace App\Jobs;

/**
 * 清理系统临时目录中的下载缓存（csd_ 前缀）。
 */
final class CleanupTempFilesJob implements JobInterface
{
    public function handle(array $payload): array
    {
        $ttl = max(60, (int)($payload['ttl'] ?? 86400));
        $prefix = (string)($payload['prefix'] ?? 'csd_');
        $cutoff = time() - $ttl;
        $removed = 0;
        foreach (glob(sys_get_temp_dir() . '/' . $prefix . '*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < $cutoff && @unlink($file)) {
                $removed++;
            }
        }
        return ['removed' => $removed];
    }
}

<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Storage\StorageManager;

/**
 * 清理超时未完成的上传临时分片（storage/uploads/_tmp）。
 */
final class CleanupUploadsJob implements JobInterface
{
    public function handle(array $payload): array
    {
        $ttl = max(60, (int)($payload['ttl'] ?? 86400));
        $base = StorageManager::local()->baseDir() . '/_tmp';
        if (!is_dir($base)) {
            return ['removed' => 0, 'dirs' => 0];
        }
        $removed = 0;
        $dirs = 0;
        $cutoff = time() - $ttl;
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
        return ['removed' => $removed, 'dirs' => $dirs];
    }
}

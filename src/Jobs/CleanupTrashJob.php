<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Services\ExportService;
use App\Services\RecycleBinService;

/**
 * 回收站过期清理任务（P3 F-07）：彻底删除超过保留期（默认 30 天）的已软删除条目，
 * 同时清理过期的批量打包缓存文件。由常驻 worker 或定时脚本入队执行。
 */
final class CleanupTrashJob implements JobInterface
{
    public function handle(array $payload): array
    {
        $days = max(1, (int)($payload['days'] ?? RecycleBinService::RETENTION_DAYS));
        $limit = max(1, (int)($payload['limit'] ?? 200));
        $purged = RecycleBinService::purgeExpired($days, $limit);
        $exports = ExportService::cleanupExpired();
        return [
            'days' => $days,
            'purged_files' => $purged['purged_files'],
            'purged_dirs' => $purged['purged_dirs'],
            'freed_bytes' => $purged['freed_bytes'],
            'exports_removed' => $exports,
        ];
    }
}

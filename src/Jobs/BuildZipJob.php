<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Services\ExportService;

/**
 * 批量下载打包任务（P3 F-09）：在 worker 中构建 ZIP，状态写回 Redis。
 */
final class BuildZipJob implements JobInterface
{
    public function handle(array $payload): array
    {
        $exportId = (string)($payload['export_id'] ?? '');
        if (!preg_match('/^[a-f0-9]{16,64}$/', $exportId)) {
            throw new \RuntimeException('invalid export id');
        }
        return ExportService::build($exportId);
    }
}

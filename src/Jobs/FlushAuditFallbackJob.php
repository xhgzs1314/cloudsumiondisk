<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Services\AuditService;

/**
 * 将审计兜底文件补写入 audit_log 表。
 */
final class FlushAuditFallbackJob implements JobInterface
{
    public function handle(array $payload): array
    {
        return ['flushed' => AuditService::flushFallback()];
    }
}

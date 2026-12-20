<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\AuditRepository;
use App\Support\Logger;
use App\Support\Security;

/**
 * 审计服务（P2 A-09）：audit_log 表 + 文件日志双写，写库失败自动落兜底文件。
 */
final class AuditService
{
    public static function record(
        string $action,
        string $targetType = '',
        string $targetId = '',
        ?string $actorId = null,
        mixed $detail = ''
    ): void {
        $entry = [
            'action' => $action,
            'actor_id' => $actorId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'detail' => is_scalar($detail) || $detail === null
                ? (string)$detail
                : (string)json_encode($detail, JSON_UNESCAPED_UNICODE),
            'ip' => Security::clientIp(),
            'user_agent' => Security::userAgent(),
            'created_at' => date('Y-m-d H:i:s'),
        ];
        Logger::audit($entry);
        try {
            (new AuditRepository())->insert($entry);
        } catch (\Throwable $e) {
            Logger::error('audit db insert failed: ' . $e->getMessage(), ['action' => $action]);
            self::appendFallback($entry);
        }
    }

    private static function fallbackFile(): string
    {
        return Logger::logDir() . '/audit-fallback.jsonl';
    }

    private static function appendFallback(array $entry): void
    {
        $dir = Logger::logDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        @file_put_contents(
            self::fallbackFile(),
            json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * 将兜底文件补写入 audit_log 表；返回成功条数。
     */
    public static function flushFallback(): int
    {
        $file = self::fallbackFile();
        if (!is_file($file)) {
            return 0;
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $remaining = [];
        $ok = 0;
        $repo = new AuditRepository();
        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry)) {
                continue;
            }
            try {
                $repo->insert($entry);
                $ok++;
            } catch (\Throwable $e) {
                $remaining[] = $line;
            }
        }
        if ($remaining) {
            file_put_contents($file, implode(PHP_EOL, $remaining) . PHP_EOL, LOCK_EX);
        } else {
            @unlink($file);
        }
        return $ok;
    }

    /** @param array<string,string> $filters */
    public static function search(array $filters = [], int $limit = 100, int $offset = 0): array
    {
        return (new AuditRepository())->search($filters, $limit, $offset);
    }

    /** @param array<string,string> $filters */
    public static function count(array $filters = []): int
    {
        return (new AuditRepository())->count($filters);
    }
}

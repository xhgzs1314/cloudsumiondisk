<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 集中日志（P2 A-09）
 * - 应用日志：private/logs/app-YYYY-MM-DD.log（JSON 行）
 * - 审计文件日志：private/logs/audit.log（JSON 行，与 audit_log 表双写）
 */
final class Logger
{
    /** @var bool */
    private static bool $testEcho = false;

    public static function setTestEcho(bool $on): void
    {
        self::$testEcho = $on;
    }

    public static function log(string $level, string $message, array $context = []): void
    {
        $dir = self::logDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $entry = [
            'at' => date('c'),
            'level' => strtoupper($level),
            'message' => $message,
            'context' => self::sanitize($context),
            'path' => $_SERVER['REQUEST_URI'] ?? null,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        @file_put_contents($dir . '/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        if (self::$testEcho && in_array(strtoupper($level), ['ERROR', 'WARNING', 'CRITICAL'], true)) {
            @file_put_contents('php://stderr', '[LOG] ' . $message . PHP_EOL);
        }
    }

    public static function info(string $message, array $context = []): void
    {
        self::log('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::log('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::log('error', $message, $context);
    }

    public static function audit(array $entry): void
    {
        $dir = self::logDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $entry = array_merge(['at' => date('c')], self::sanitize($entry));
        @file_put_contents(
            $dir . '/audit.log',
            json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    public static function logDir(): string
    {
        $cfg = Config::get('logs', null);
        if (is_array($cfg) && !empty($cfg['dir'])) {
            return (string)$cfg['dir'];
        }
        if (is_array($cfg) && isset($cfg['dir'])) {
            return (string)$cfg['dir'];
        }
        $app = Config::app();
        if (isset($app['logs']['dir']) && is_string($app['logs']['dir']) && $app['logs']['dir'] !== '') {
            return $app['logs']['dir'];
        }
        return CSD_PRIVATE_PATH . '/logs';
    }

    private static function sanitize(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 4) {
            return '[truncated]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $key = (string)$k;
                if (preg_match('/pass|token|secret|key/i', $key)) {
                    $out[$key] = '[redacted]';
                } else {
                    $out[$key] = self::sanitize($v, $depth + 1);
                }
            }
            return $out;
        }
        if (is_object($value)) {
            return get_class($value);
        }
        if (is_string($value) && strlen($value) > 2000) {
            return substr($value, 0, 2000) . '...';
        }
        return $value;
    }
}

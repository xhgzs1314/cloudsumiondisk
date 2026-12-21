<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 运行监控指标采集（Q-04）
 *
 * 使用 Redis 按分钟分桶保存轻量计数，全部写入失败静默（监控不得影响主流程）：
 *  - csd:mon:req:{YmdHi}    Hash   total / 2xx..5xx / dur_ms / slow
 *  - csd:mon:5xx:{YmdHi}    Hash   "{METHOD} {route}" => 5xx 次数
 *  - csd:mon:php:{YmdHi}    Hash   warning / fatal
 *  - csd:mon:pay:{YmdHi}    Hash   notify_ok / notify_fail
 *  - csd:mon:pay:recent     List   最近支付通知失败（最多 20 条）
 *  - csd:mon:queue:dead     List   最近队列死信（最多 20 条）
 *  - csd:mon:alerts:recent  List   最近告警记录（最多 50 条）
 */
final class Metrics
{
    public const PREFIX = 'csd:mon:';
    public const TTL = 604800; // 7 天

    private static bool $booted = false;
    private static float $startedAt = 0.0;

    /** 在 bootstrap 中注册请求生命周期采集（CLI 不采集）。 */
    public static function boot(): void
    {
        if (self::$booted || PHP_SAPI === 'cli') {
            return;
        }
        self::$booted = true;
        self::$startedAt = microtime(true);
        register_shutdown_function([self::class, 'onShutdown']);
    }

    public static function onShutdown(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        try {
            $status = http_response_code();
            if (!is_int($status) || $status < 100) {
                $status = 200;
            }
            $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
            $path = parse_url($uri, PHP_URL_PATH);
            $path = is_string($path) && $path !== '' ? $path : '/';
            $durationMs = self::$startedAt > 0 ? (microtime(true) - self::$startedAt) * 1000 : 0.0;
            self::recordHttp($status, $method, self::normalizePath($path), $durationMs);
        } catch (\Throwable $e) {
            // 监控失败不得影响响应
        }
    }

    /** 归一化路由，避免动态 token/ID 造成 Redis key 膨胀。 */
    public static function normalizePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if ($path === '/') {
            return $path;
        }
        if (preg_match('#^/shared/[A-Za-z0-9_-]+/download$#', $path)) {
            return '/shared/{token}/download';
        }
        if (preg_match('#^/shared/[A-Za-z0-9_-]+$#', $path)) {
            return '/shared/{token}';
        }
        if (preg_match('#^/share/[^/]+$#', $path)) {
            return '/share/{token}';
        }
        if (preg_match('#^/console/[A-Za-z0-9_-]{16,}$#', $path)) {
            return '/console/{token}';
        }
        if (preg_match('#^/dav(?:/.*)?$#', $path)) {
            return '/dav';
        }
        return mb_substr($path, 0, 120);
    }

    public static function minuteOf(int $timestamp): string
    {
        return date('YmdHi', $timestamp);
    }

    public static function recordHttp(int $status, string $method, string $route, float $durationMs, ?int $now = null): void
    {
        try {
            $now = $now ?? time();
            $minute = self::minuteOf($now);
            $redis = RedisClient::connection();
            $reqKey = self::PREFIX . 'req:' . $minute;
            $class = (int)floor($status / 100);
            $redis->hIncrBy($reqKey, 'total', 1);
            if ($class >= 2 && $class <= 5) {
                $redis->hIncrBy($reqKey, $class . 'xx', 1);
            }
            $redis->hIncrByFloat($reqKey, 'dur_ms', max(0.0, $durationMs));
            if ($durationMs >= 5000.0) {
                $redis->hIncrBy($reqKey, 'slow', 1);
            }
            $redis->expire($reqKey, self::TTL);
            if ($status >= 500) {
                $routeKey = self::PREFIX . '5xx:' . $minute;
                $redis->hIncrBy($routeKey, strtoupper($method) . ' ' . $route, 1);
                $redis->expire($routeKey, self::TTL);
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** 记录 PHP 错误（warning / fatal），供错误率与告警使用。 */
    public static function recordPhpEvent(string $kind, ?int $now = null): void
    {
        try {
            $now = $now ?? time();
            $key = self::PREFIX . 'php:' . self::minuteOf($now);
            $redis = RedisClient::connection();
            $redis->hIncrBy($key, $kind === 'fatal' ? 'fatal' : 'warning', 1);
            $redis->expire($key, self::TTL);
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** 记录支付异步通知结果与最近失败详情。 */
    public static function recordPaymentNotify(bool $ok, string $orderNo, string $reason = '', ?int $now = null): void
    {
        try {
            $now = $now ?? time();
            $key = self::PREFIX . 'pay:' . self::minuteOf($now);
            $redis = RedisClient::connection();
            $redis->hIncrBy($key, $ok ? 'notify_ok' : 'notify_fail', 1);
            $redis->expire($key, self::TTL);
            if (!$ok) {
                $entry = json_encode([
                    'at' => date('c', $now),
                    'order' => $orderNo,
                    'reason' => mb_substr($reason, 0, 200),
                    'ip' => (string)(Security::clientIp()),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $listKey = self::PREFIX . 'pay:recent';
                $redis->lPush($listKey, (string)$entry);
                $redis->lTrim($listKey, 0, 19);
                $redis->expire($listKey, self::TTL);
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** 记录队列死信（进入 dead 队列时调用）。 */
    public static function recordQueueDead(string $jobClass, string $jobId, string $error): void
    {
        try {
            $redis = RedisClient::connection();
            $entry = json_encode([
                'at' => date('c'),
                'id' => $jobId,
                'class' => $jobClass,
                'error' => mb_substr($error, 0, 300),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $listKey = self::PREFIX . 'queue:dead';
            $redis->lPush($listKey, (string)$entry);
            $redis->lTrim($listKey, 0, 19);
            $redis->expire($listKey, self::TTL);
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** 追加一条已触发告警记录（由 MonitorService::dispatchAlerts 调用）。 */
    public static function recordAlert(array $alert): void
    {
        try {
            $redis = RedisClient::connection();
            $listKey = self::PREFIX . 'alerts:recent';
            $redis->lPush($listKey, (string)json_encode($alert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $redis->lTrim($listKey, 0, 49);
            $redis->expire($listKey, self::TTL);
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** 读取最近列表（JSON 解码后数组，新的在前）。 */
    public static function recent(string $suffix, int $limit = 20): array
    {
        try {
            $redis = RedisClient::connection();
            $rows = $redis->lRange(self::PREFIX . $suffix, 0, max(0, $limit - 1));
            if (!is_array($rows)) {
                return [];
            }
            $out = [];
            foreach ($rows as $raw) {
                $decoded = json_decode((string)$raw, true);
                if (is_array($decoded)) {
                    $out[] = $decoded;
                }
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }
}

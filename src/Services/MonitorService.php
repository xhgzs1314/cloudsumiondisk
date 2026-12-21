<?php
declare(strict_types=1);

namespace App\Services;

use App\Jobs\Queue;
use App\Support\Logger;
use App\Support\Metrics;
use App\Support\RedisClient;
use App\Support\Settings;

/**
 * 运行监控与阈值告警（Q-04）
 *
 * 数据来源：Metrics 写入的 Redis 分钟桶 + 队列实时统计 + 支付通知失败/死信/告警历史列表。
 * 告警规则可由 private/settings.php 的 `monitor` 段覆盖，webhook 亦可由环境变量 CSD_ALERT_WEBHOOK 指定。
 */
final class MonitorService
{
    /** @var array<string,mixed> */
    public const DEFAULTS = [
        'window_minutes' => 5,
        'http_5xx_min' => 3,          // 窗口内 5xx 绝对次数
        'http_5xx_rate' => 0.05,      // 5xx 占请求比例
        'http_5xx_min_requests' => 20, // 计算比例的最小请求数
        'php_fatal_min' => 1,         // 窗口内致命错误/异常次数
        'php_warning_min' => 20,      // 窗口内 PHP 警告次数
        'php_error_rate' => 0.05,     // PHP 错误事件 / 请求数
        'php_rate_min_requests' => 20,
        'queue_ready_max' => 100,     // 队列积压阈值
        'queue_delayed_max' => 200,   // 延迟队列阈值
        'queue_dead_max' => 0,        // 死信阈值（默认任何死信即告警）
        'pay_notify_fail_min' => 1,   // 窗口内支付通知失败次数
        'alert_cooldown_sec' => 300,  // 同类告警冷却
        'alert_webhook' => '',        // 告警 webhook URL（POST JSON）
    ];

    /** @return array<string,mixed> */
    public static function thresholds(): array
    {
        $configured = Settings::get('monitor', []);
        if (!is_array($configured)) {
            $configured = [];
        }
        $out = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            if (array_key_exists($key, $configured)) {
                $out[$key] = is_int($default) ? (int)$configured[$key] : (is_float($default) ? (float)$configured[$key] : (string)$configured[$key]);
            }
        }
        $envWebhook = getenv('CSD_ALERT_WEBHOOK');
        if ($envWebhook !== false && trim((string)$envWebhook) !== '') {
            $out['alert_webhook'] = trim((string)$envWebhook);
        }
        $out['window_minutes'] = max(1, min(1440, (int)$out['window_minutes']));
        $out['queue_ready_max'] = max(0, (int)$out['queue_ready_max']);
        $out['queue_delayed_max'] = max(0, (int)$out['queue_delayed_max']);
        $out['queue_dead_max'] = max(0, (int)$out['queue_dead_max']);
        $out['alert_cooldown_sec'] = max(30, (int)$out['alert_cooldown_sec']);
        return $out;
    }

    /**
     * 生成监控快照（窗口默认取配置，指定窗口则覆盖并限制在 1..1440 分钟）。
     * @return array<string,mixed>
     */
    public static function snapshot(?int $windowMinutes = null, ?int $now = null): array
    {
        $thresholds = self::thresholds();
        $window = $windowMinutes !== null && $windowMinutes > 0 ? $windowMinutes : (int)$thresholds['window_minutes'];
        $window = max(1, min(1440, $window));
        $now = $now ?? time();
        $start = $now - ($window - 1) * 60;
        $http = ['total' => 0, 's2xx' => 0, 's3xx' => 0, 's4xx' => 0, 's5xx' => 0, 'slow' => 0, 'dur_ms' => 0.0];
        $php = ['warnings' => 0, 'fatals' => 0];
        $pay = ['notify_ok' => 0, 'notify_fail' => 0];
        $routes = [];
        $minuteTimeline = [];
        try {
            $redis = RedisClient::connection();
            for ($ts = $start; $ts <= $now; $ts += 60) {
                $minute = Metrics::minuteOf($ts);
                $reqHash = $redis->hGetAll(Metrics::PREFIX . 'req:' . $minute);
                if (is_array($reqHash) && $reqHash) {
                    $mTotal = (int)($reqHash['total'] ?? 0);
                    $http['total'] += $mTotal;
                    $http['s2xx'] += (int)($reqHash['2xx'] ?? 0);
                    $http['s3xx'] += (int)($reqHash['3xx'] ?? 0);
                    $http['s4xx'] += (int)($reqHash['4xx'] ?? 0);
                    $http['s5xx'] += (int)($reqHash['5xx'] ?? 0);
                    $http['slow'] += (int)($reqHash['slow'] ?? 0);
                    $http['dur_ms'] += (float)($reqHash['dur_ms'] ?? 0);
                    $minuteTimeline[] = ['minute' => $minute, 'total' => $mTotal, 's5xx' => (int)($reqHash['5xx'] ?? 0)];
                }
                $routeHash = $redis->hGetAll(Metrics::PREFIX . '5xx:' . $minute);
                if (is_array($routeHash)) {
                    foreach ($routeHash as $route => $count) {
                        $routes[(string)$route] = ($routes[(string)$route] ?? 0) + (int)$count;
                    }
                }
                $phpHash = $redis->hGetAll(Metrics::PREFIX . 'php:' . $minute);
                if (is_array($phpHash)) {
                    $php['warnings'] += (int)($phpHash['warning'] ?? 0);
                    $php['fatals'] += (int)($phpHash['fatal'] ?? 0);
                }
                $payHash = $redis->hGetAll(Metrics::PREFIX . 'pay:' . $minute);
                if (is_array($payHash)) {
                    $pay['notify_ok'] += (int)($payHash['notify_ok'] ?? 0);
                    $pay['notify_fail'] += (int)($payHash['notify_fail'] ?? 0);
                }
            }
        } catch (\Throwable $e) {
            // Redis 不可用时返回可用性标记，不让监控页 500
            $http['unavailable'] = true;
        }
        $http['avg_ms'] = $http['total'] > 0 ? round($http['dur_ms'] / $http['total'], 2) : 0.0;
        $http['5xx_rate'] = $http['total'] > 0 ? round($http['s5xx'] / $http['total'], 4) : 0.0;
        $http['dur_ms'] = round($http['dur_ms'], 2);
        arsort($routes);
        $topRoutes = [];
        foreach (array_slice($routes, 0, 10, true) as $route => $count) {
            $topRoutes[] = ['route' => (string)$route, 'count' => (int)$count];
        }
        $php['error_rate'] = $http['total'] > 0 ? round(($php['warnings'] + $php['fatals']) / $http['total'], 4) : 0.0;

        $queue = ['ready' => 0, 'delayed' => 0, 'dead' => 0, 'counters' => [], 'available' => true];
        try {
            $stats = (new Queue())->stats();
            $queue = [
                'ready' => (int)($stats['ready'] ?? 0),
                'delayed' => (int)($stats['delayed'] ?? 0),
                'dead' => (int)($stats['dead'] ?? 0),
                'counters' => is_array($stats['counters'] ?? null) ? $stats['counters'] : [],
                'available' => true,
            ];
        } catch (\Throwable $e) {
            $queue['available'] = false;
        }

        $snapshot = [
            'generated_at' => date('c', $now),
            'window_minutes' => $window,
            'window_start' => date('c', $start),
            'http' => $http,
            'php' => $php,
            'queue' => $queue,
            'payment' => [
                'notify_ok' => $pay['notify_ok'],
                'notify_fail' => $pay['notify_fail'],
                'recent_failures' => Metrics::recent('pay:recent', 20),
            ],
            'queue_recent_dead' => Metrics::recent('queue:dead', 20),
            'top_5xx_routes' => $topRoutes,
            'timeline' => $minuteTimeline,
            'thresholds' => $thresholds,
        ];
        $snapshot['alerts'] = self::evaluate($snapshot);
        $snapshot['alert_history'] = Metrics::recent('alerts:recent', 20);
        return $snapshot;
    }

    /**
     * 根据阈值评估告警列表。
     * @param array<string,mixed> $snapshot
     * @return array<int,array<string,mixed>>
     */
    public static function evaluate(array $snapshot): array
    {
        $th = is_array($snapshot['thresholds'] ?? null) ? $snapshot['thresholds'] : self::thresholds();
        $http = $snapshot['http'] ?? [];
        $php = $snapshot['php'] ?? [];
        $queue = $snapshot['queue'] ?? [];
        $pay = $snapshot['payment'] ?? [];
        $window = (int)($snapshot['window_minutes'] ?? $th['window_minutes']);
        $alerts = [];
        $add = static function (string $key, string $severity, string $title, string $message, float $value, float $threshold, string $unit = '') use (&$alerts): void {
            $alerts[] = [
                'key' => $key,
                'severity' => $severity,
                'title' => $title,
                'message' => $message,
                'value' => $value,
                'threshold' => $threshold,
                'unit' => $unit,
                'window_minutes' => 0,
            ];
        };

        $total = (int)($http['total'] ?? 0);
        $s5xx = (int)($http['s5xx'] ?? 0);
        if ($s5xx >= (int)$th['http_5xx_min']) {
            $add('http_5xx_count', 'critical', '接口 5xx 异常', sprintf('最近 %d 分钟出现 %d 次 5xx 响应（阈值 ≥%d）', $window, $s5xx, (int)$th['http_5xx_min']), (float)$s5xx, (float)$th['http_5xx_min'], '次');
        } elseif ($total >= (int)$th['http_5xx_min_requests'] && (float)($http['5xx_rate'] ?? 0) >= (float)$th['http_5xx_rate']) {
            $rate = (float)$http['5xx_rate'];
            $add('http_5xx_rate', 'critical', '接口 5xx 占比过高', sprintf('最近 %d 分钟 5xx 占比 %.2f%%（%d/%d，阈值 ≥%.2f%%）', $window, $rate * 100, $s5xx, $total, (float)$th['http_5xx_rate'] * 100), $rate, (float)$th['http_5xx_rate'], 'ratio');
        }
        $fatals = (int)($php['fatals'] ?? 0);
        if ($fatals >= (int)$th['php_fatal_min']) {
            $add('php_fatal', 'critical', 'PHP 致命错误', sprintf('最近 %d 分钟 PHP 致命错误/未捕获异常 %d 次（阈值 ≥%d）', $window, $fatals, (int)$th['php_fatal_min']), (float)$fatals, (float)$th['php_fatal_min'], '次');
        }
        $warnings = (int)($php['warnings'] ?? 0);
        if ($warnings >= (int)$th['php_warning_min']) {
            $add('php_warning', 'warning', 'PHP 警告偏多', sprintf('最近 %d 分钟 PHP 警告 %d 次（阈值 ≥%d）', $window, $warnings, (int)$th['php_warning_min']), (float)$warnings, (float)$th['php_warning_min'], '次');
        }
        $phpRate = (float)($php['error_rate'] ?? 0);
        if ($total >= (int)$th['php_rate_min_requests'] && $phpRate >= (float)$th['php_error_rate']) {
            $add('php_error_rate', 'warning', 'PHP 错误率偏高', sprintf('最近 %d 分钟 PHP 错误率 %.2f%%（阈值 ≥%.2f%%）', $window, $phpRate * 100, (float)$th['php_error_rate'] * 100), $phpRate, (float)$th['php_error_rate'], 'ratio');
        }
        if (!empty($queue['available'])) {
            $ready = (int)($queue['ready'] ?? 0);
            $delayed = (int)($queue['delayed'] ?? 0);
            $dead = (int)($queue['dead'] ?? 0);
            if ($ready > (int)$th['queue_ready_max']) {
                $add('queue_backlog', 'warning', '队列积压', sprintf('待执行任务 %d 个（阈值 >%d）', $ready, (int)$th['queue_ready_max']), (float)$ready, (float)$th['queue_ready_max'], '个');
            }
            if ($delayed > (int)$th['queue_delayed_max']) {
                $add('queue_delayed', 'warning', '延迟队列积压', sprintf('延迟任务 %d 个（阈值 >%d）', $delayed, (int)$th['queue_delayed_max']), (float)$delayed, (float)$th['queue_delayed_max'], '个');
            }
            if ($dead > (int)$th['queue_dead_max']) {
                $add('queue_dead', 'critical', '队列死信', sprintf('死信任务 %d 个（阈值 >%d）', $dead, (int)$th['queue_dead_max']), (float)$dead, (float)$th['queue_dead_max'], '个');
            }
        }
        $notifyFail = (int)($pay['notify_fail'] ?? 0);
        if ($notifyFail >= (int)$th['pay_notify_fail_min']) {
            $add('pay_notify_fail', 'critical', '支付通知失败', sprintf('最近 %d 分钟支付异步通知失败 %d 次（阈值 ≥%d）', $window, $notifyFail, (int)$th['pay_notify_fail_min']), (float)$notifyFail, (float)$th['pay_notify_fail_min'], '次');
        }
        foreach ($alerts as &$alert) {
            $alert['window_minutes'] = $window;
        }
        unset($alert);
        return $alerts;
    }

    /**
     * 派发告警：按 key 冷却去重、记录历史、写审计/日志，并可选 POST 到 webhook。
     * @param array<int,array<string,mixed>> $alerts
     * @return array<int,array<string,mixed>> 本次实际派发的告警
     */
    public static function dispatchAlerts(array $alerts, ?int $cooldownSec = null): array
    {
        if (!$alerts) {
            return [];
        }
        $th = self::thresholds();
        $cooldown = $cooldownSec ?? (int)$th['alert_cooldown_sec'];
        $dispatched = [];
        try {
            $redis = RedisClient::connection();
            foreach ($alerts as $alert) {
                $key = (string)($alert['key'] ?? 'unknown');
                $cdKey = Metrics::PREFIX . 'alert:cd:' . $key;
                $acquired = $redis->set($cdKey, '1', ['nx', 'ex' => max(30, $cooldown)]);
                if ($acquired === false) {
                    continue;
                }
                $entry = $alert;
                $entry['at'] = date('c');
                Metrics::recordAlert($entry);
                AuditService::record('monitor_alert', 'metric', $key, null, (string)($alert['message'] ?? ''));
                Logger::warning('monitor alert: ' . (string)($alert['message'] ?? $key), ['key' => $key, 'value' => $alert['value'] ?? null]);
                $dispatched[] = $entry;
            }
        } catch (\Throwable $e) {
            Logger::error('monitor dispatch failed: ' . $e->getMessage());
            return [];
        }
        $webhook = trim((string)($th['alert_webhook'] ?? ''));
        if ($dispatched && $webhook !== '') {
            self::sendWebhook($webhook, $dispatched);
        }
        return $dispatched;
    }

    /** @param array<int,array<string,mixed>> $alerts */
    private static function sendWebhook(string $url, array $alerts): void
    {
        if (!function_exists('curl_init') || !filter_var($url, FILTER_VALIDATE_URL)) {
            Logger::warning('monitor webhook invalid: ' . $url);
            return;
        }
        $payload = json_encode([
            'source' => 'cloudsumion-disk',
            'at' => date('c'),
            'alerts' => $alerts,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: CloudsumionMonitor/1.0'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $ca = \App\Storage\S3Storage::resolveCaBundle([]);
        if ($ca !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
        }
        $result = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($result === false || $code >= 400) {
            Logger::warning('monitor webhook failed: ' . ($err !== '' ? $err : ('HTTP ' . $code)));
        }
    }
}

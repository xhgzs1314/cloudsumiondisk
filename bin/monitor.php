<?php
/**
 * 运行监控与告警 CLI（Q-04）
 * 用法：
 *   php bin/monitor.php [--window=5] [--text]       查看窗口快照（默认 JSON）
 *   php bin/monitor.php --alert [--window=5]        评估并派发告警（冷却去重 + 审计 + webhook）
 * 退出码：--alert 模式下存在活动告警返回 1（供 cron / 探活判断）；普通查看恒返回 0。
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\MonitorService;

$args = array_slice($argv, 1);
$window = null;
$alertMode = false;
$textMode = false;
$quiet = false;
foreach ($args as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php bin/monitor.php [--window=5] [--text] [--alert] [--quiet]\n";
        exit(0);
    }
    if ($arg === '--alert') {
        $alertMode = true;
    } elseif ($arg === '--text') {
        $textMode = true;
    } elseif ($arg === '--quiet') {
        $quiet = true;
    } elseif (str_starts_with($arg, '--window=')) {
        $window = max(1, (int)substr($arg, 9));
    }
}

try {
    $snapshot = MonitorService::snapshot($window);
    $alerts = is_array($snapshot['alerts'] ?? null) ? $snapshot['alerts'] : [];
    $dispatched = $alertMode ? MonitorService::dispatchAlerts($alerts) : [];
} catch (\Throwable $e) {
    fwrite(STDERR, 'monitor failed: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

if ($quiet) {
    exit($alertMode && $alerts ? 1 : 0);
}

if ($textMode) {
    $http = $snapshot['http'];
    $php = $snapshot['php'];
    $queue = $snapshot['queue'];
    $pay = $snapshot['payment'];
    echo 'Window: last ' . (int)$snapshot['window_minutes'] . " min\n";
    echo 'HTTP: total=' . (int)$http['total'] . ' 5xx=' . (int)$http['s5xx'] . ' rate=' . number_format((float)$http['5xx_rate'] * 100, 2) . '% avg_ms=' . $http['avg_ms'] . "\n";
    echo 'PHP: warnings=' . (int)$php['warnings'] . ' fatals=' . (int)$php['fatals'] . ' error_rate=' . number_format((float)$php['error_rate'] * 100, 2) . "%\n";
    echo 'Queue: ready=' . (int)$queue['ready'] . ' delayed=' . (int)$queue['delayed'] . ' dead=' . (int)$queue['dead'] . "\n";
    echo 'Payment notify: ok=' . (int)$pay['notify_ok'] . ' fail=' . (int)$pay['notify_fail'] . "\n";
    if ($alerts) {
        echo "Alerts:\n";
        foreach ($alerts as $alert) {
            echo '  [' . $alert['severity'] . '] ' . $alert['title'] . ': ' . $alert['message'] . "\n";
        }
    } else {
        echo "Alerts: none\n";
    }
    if ($alertMode) {
        echo 'Dispatched: ' . count($dispatched) . "\n";
    }
    exit($alertMode && $alerts ? 1 : 0);
}

echo json_encode([
    'ok' => empty($alerts),
    'alert_mode' => $alertMode,
    'snapshot' => $snapshot,
    'dispatched' => $dispatched,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
exit($alertMode && $alerts ? 1 : 0);

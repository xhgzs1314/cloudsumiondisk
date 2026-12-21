<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Jobs\Queue;
use App\Services\MonitorService;
use App\Support\Metrics;
use App\Support\RedisClient;
use PHPUnit\Framework\TestCase;

/**
 * Q-04 运行监控与告警集成测试（Redis 真实读写；不依赖外部网络）
 */
final class MonitorIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clearMonitorKeys();
        try {
            $redis = RedisClient::connection();
            foreach ((array)$redis->keys('csd:q:mon-unit:*') as $key) {
                $redis->del((string)$key);
            }
        } catch (\Throwable $e) {
        }
    }

    protected function tearDown(): void
    {
        $this->clearMonitorKeys();
        try {
            $redis = RedisClient::connection();
            foreach ((array)$redis->keys('csd:q:mon-unit:*') as $key) {
                $redis->del((string)$key);
            }
        } catch (\Throwable $e) {
        }
    }

    private function clearMonitorKeys(): void
    {
        try {
            $redis = RedisClient::connection();
            foreach ((array)$redis->keys(Metrics::PREFIX . '*') as $key) {
                $redis->del((string)$key);
            }
        } catch (\Throwable $e) {
        }
    }

    public function testNormalizePathCollapsesDynamicSegments(): void
    {
        $this->assertSame('/shared/{token}', Metrics::normalizePath('/shared/aabbccdd11223344'));
        $this->assertSame('/shared/{token}/download', Metrics::normalizePath('/shared/aabbccdd11223344/download'));
        $this->assertSame('/share/{token}', Metrics::normalizePath('/share/73tdI4MTBO7eBHuiHP0'));
        $this->assertSame('/console/{token}', Metrics::normalizePath('/console/AbCdEfGhIjKlMnOpQrSt'));
        $this->assertSame('/dav', Metrics::normalizePath('/dav/user/file.txt'));
        $this->assertSame('/api-docs.php', Metrics::normalizePath('/api-docs.php'));
    }

    public function testSnapshotAggregatesHttpPhpPaymentAndRecordsAlerts(): void
    {
        $now = time();
        // 14 请求：10×200 + 2×302 + 1×404 + 1×500
        for ($i = 0; $i < 10; $i++) {
            Metrics::recordHttp(200, 'GET', '/api-docs.php', 15.0, $now);
        }
        Metrics::recordHttp(302, 'GET', '/console/upload.php', 4.0, $now);
        Metrics::recordHttp(302, 'GET', '/console/upload.php', 4.0, $now);
        Metrics::recordHttp(404, 'GET', '/missing', 2.0, $now);
        Metrics::recordHttp(500, 'POST', '/upload/init', 80.0, $now);
        Metrics::recordHttp(200, 'GET', '/api-docs.php', 6000.0, $now); // slow

        Metrics::recordPhpEvent('warning', $now);
        Metrics::recordPhpEvent('warning', $now);
        Metrics::recordPhpEvent('fatal', $now);
        Metrics::recordPaymentNotify(false, 'MON-ORDER-1', 'verify failed', $now);
        Metrics::recordPaymentNotify(false, 'MON-ORDER-2', 'amount mismatch', $now);
        Metrics::recordPaymentNotify(true, 'MON-ORDER-3', '', $now);
        Metrics::recordQueueDead('App\\Jobs\\FakeJob', 'job-1', 'boom');

        $snapshot = MonitorService::snapshot(5, $now);
        $this->assertSame(15, $snapshot['http']['total']);
        $this->assertSame(1, $snapshot['http']['s5xx']);
        $this->assertSame(1, $snapshot['http']['s4xx']);
        $this->assertSame(2, $snapshot['http']['s3xx']);
        $this->assertSame(1, $snapshot['http']['slow']);
        $this->assertSame(2, $snapshot['php']['warnings']);
        $this->assertSame(1, $snapshot['php']['fatals']);
        $this->assertSame(1, $snapshot['payment']['notify_ok']);
        $this->assertSame(2, $snapshot['payment']['notify_fail']);
        $this->assertSame('MON-ORDER-2', $snapshot['payment']['recent_failures'][0]['order']);
        $this->assertSame('App\\Jobs\\FakeJob', $snapshot['queue_recent_dead'][0]['class']);
        $this->assertNotEmpty($snapshot['top_5xx_routes']);
        $this->assertSame('POST /upload/init', $snapshot['top_5xx_routes'][0]['route']);
        $keys = array_column($snapshot['alerts'], 'key');
        $this->assertContains('php_fatal', $keys);
        $this->assertContains('pay_notify_fail', $keys);
    }

    public function testEvaluateThresholdsBacklogRateAndHealthy(): void
    {
        $thresholds = MonitorService::thresholds();
        $base = [
            'window_minutes' => 5,
            'thresholds' => $thresholds,
            'http' => ['total' => 50, 's5xx' => 0, '5xx_rate' => 0.0],
            'php' => ['warnings' => 0, 'fatals' => 0, 'error_rate' => 0.0],
            'queue' => ['ready' => 0, 'delayed' => 0, 'dead' => 0, 'available' => true],
            'payment' => ['notify_ok' => 10, 'notify_fail' => 0],
        ];
        $this->assertSame([], MonitorService::evaluate($base));

        // 5xx 次数达到阈值
        $bad = $base;
        $bad['http'] = ['total' => 50, 's5xx' => 3, '5xx_rate' => 0.06];
        $keys = array_column(MonitorService::evaluate($bad), 'key');
        $this->assertContains('http_5xx_count', $keys);

        // 请求量大时按占比触发
        $rate = $base;
        $rate['http'] = ['total' => 100, 's5xx' => 2, '5xx_rate' => 0.02];
        $this->assertNotContains('http_5xx_rate', array_column(MonitorService::evaluate($rate), 'key'));
        $rate['http'] = ['total' => 40, 's5xx' => 2, '5xx_rate' => 0.05];
        $this->assertContains('http_5xx_rate', array_column(MonitorService::evaluate($rate), 'key'));

        // PHP 错误率与警告/致命
        $php = $base;
        $php['php'] = ['warnings' => 25, 'fatals' => 1, 'error_rate' => 0.52];
        $phpKeys = array_column(MonitorService::evaluate($php), 'key');
        $this->assertContains('php_fatal', $phpKeys);
        $this->assertContains('php_warning', $phpKeys);
        $this->assertContains('php_error_rate', $phpKeys);

        // 队列积压与延迟队列
        $queue = $base;
        $queue['queue'] = ['ready' => 101, 'delayed' => 201, 'dead' => 1, 'available' => true];
        $queueKeys = array_column(MonitorService::evaluate($queue), 'key');
        $this->assertContains('queue_backlog', $queueKeys);
        $this->assertContains('queue_delayed', $queueKeys);
        $this->assertContains('queue_dead', $queueKeys);

        // 支付通知失败
        $pay = $base;
        $pay['payment'] = ['notify_ok' => 1, 'notify_fail' => 1];
        $this->assertContains('pay_notify_fail', array_column(MonitorService::evaluate($pay), 'key'));
    }

    public function testDispatchAlertsCooldownDedupeAndHistory(): void
    {
        $alerts = [[
            'key' => 'unit_rule',
            'severity' => 'critical',
            'title' => '单元测试告警',
            'message' => '测试告警派发与冷却',
            'value' => 5,
            'threshold' => 3,
            'unit' => '次',
            'window_minutes' => 5,
        ]];
        $first = MonitorService::dispatchAlerts($alerts, 120);
        $this->assertCount(1, $first);
        $this->assertSame('unit_rule', $first[0]['key']);
        $this->assertNotEmpty($first[0]['at']);
        $second = MonitorService::dispatchAlerts($alerts, 120);
        $this->assertCount(0, $second, '冷却窗口内同类告警不应重复派发');
        $history = Metrics::recent('alerts:recent', 10);
        $this->assertNotEmpty($history);
        $this->assertSame('unit_rule', $history[0]['key']);
        $cdKey = Metrics::PREFIX . 'alert:cd:unit_rule';
        $this->assertNotFalse(RedisClient::connection()->exists($cdKey));
    }

    public function testQueueFailDeadLetterRecordsMetric(): void
    {
        $queue = new Queue('csd:q:mon-unit:');
        $id = $queue->push('App\\Jobs\\FakeJob', ['x' => 1], 0, 1);
        $job = $queue->pop();
        $this->assertIsArray($job);
        $this->assertSame($id, $job['id']);
        $retry = $queue->fail($job, 'unit boom');
        $this->assertFalse($retry, '达到 maxAttempts 应进入死信');
        $stats = $queue->stats();
        $this->assertSame(1, $stats['dead']);
        $recent = Metrics::recent('queue:dead', 5);
        $this->assertNotEmpty($recent);
        $this->assertSame('App\\Jobs\\FakeJob', $recent[0]['class']);
        $this->assertSame($id, $recent[0]['id']);
        $this->assertStringContainsString('unit boom', (string)$recent[0]['error']);
    }
}

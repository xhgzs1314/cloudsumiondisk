<?php
/**
 * 定时任务入队脚本（P3 F-07 等）
 * 建议 crontab / 计划任务每小时执行一次：php bin/schedule-jobs.php
 * 通过 Redis 去重键避免多次调用重复入队（每个任务每小时最多一次）。
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Jobs\CleanupTempFilesJob;
use App\Jobs\CleanupTrashJob;
use App\Jobs\CleanupUploadsJob;
use App\Jobs\Queue;
use App\Jobs\ReconcileOrdersJob;
use App\Support\Logger;
use App\Support\RedisClient;

$queue = new Queue();
$tasks = [
    CleanupTrashJob::class => ['days' => 30],
    CleanupUploadsJob::class => ['ttl' => 86400],
    CleanupTempFilesJob::class => ['ttl' => 86400],
    ReconcileOrdersJob::class => ['limit' => 20],
];
$pushed = [];
try {
    $redis = RedisClient::connection();
    foreach ($tasks as $class => $payload) {
        $dedupeKey = 'csd:sched:' . strtolower(str_replace('\\', ':', $class));
        if ($redis->set($dedupeKey, '1', ['nx', 'ex' => 3600]) === false) {
            continue;
        }
        $jobId = $queue->push($class, $payload, 0, 3);
        $pushed[] = ['class' => $class, 'job_id' => $jobId];
    }
} catch (\Throwable $e) {
    Logger::error('schedule jobs failed: ' . $e->getMessage());
    fwrite(STDERR, 'schedule failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
echo json_encode(['pushed' => $pushed], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;

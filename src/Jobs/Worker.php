<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Support\Logger;

/**
 * 常驻 Worker（P2 A-08）：消费队列任务，失败自动退避重试/入死信。
 */
final class Worker
{
    private Queue $queue;
    /** @var array<string,class-string<JobInterface>> */
    private array $handlers;

    /** @param array<string,class-string<JobInterface>> $handlers */
    public function __construct(?Queue $queue = null, ?array $handlers = null)
    {
        $this->queue = $queue ?? new Queue();
        $this->handlers = $handlers ?? self::defaultHandlers();
    }

    /** @return array<string,class-string<JobInterface>> */
    public static function defaultHandlers(): array
    {
        return [
            CleanupUploadsJob::class => CleanupUploadsJob::class,
            CleanupTempFilesJob::class => CleanupTempFilesJob::class,
            FlushAuditFallbackJob::class => FlushAuditFallbackJob::class,
            ReconcileOrdersJob::class => ReconcileOrdersJob::class,
            GenerateThumbnailJob::class => GenerateThumbnailJob::class,
            BuildZipJob::class => BuildZipJob::class,
            CleanupTrashJob::class => CleanupTrashJob::class,
        ];
    }

    public function register(string $jobClass, string $handlerClass): void
    {
        $this->handlers[$jobClass] = $handlerClass;
    }

    /**
     * 处理一个任务；返回 null 表示队列为空。
     * @return array{id:string,class:string,status:string,result?:mixed,error?:string}|null
     */
    public function runOnce(int $timeout = 0): ?array
    {
        $job = $this->queue->pop($timeout);
        if ($job === null) {
            return null;
        }
        $class = (string)$job['class'];
        $id = (string)$job['id'];
        $handlerClass = $this->handlers[$class] ?? (class_exists($class) ? $class : null);
        if ($handlerClass === null || !is_subclass_of($handlerClass, JobInterface::class)) {
            $this->queue->fail($job, 'handler not found: ' . $class);
            Logger::error('queue job handler missing', ['class' => $class, 'id' => $id]);
            return ['id' => $id, 'class' => $class, 'status' => 'failed', 'error' => 'handler not found'];
        }
        try {
            /** @var JobInterface $handler */
            $handler = new $handlerClass();
            $result = $handler->handle(is_array($job['payload'] ?? null) ? $job['payload'] : []);
            $this->queue->complete($job, $result);
            Logger::info('queue job done', ['id' => $id, 'class' => $class]);
            return ['id' => $id, 'class' => $class, 'status' => 'done', 'result' => $result];
        } catch (\Throwable $e) {
            $retry = $this->queue->fail($job, $e->getMessage());
            Logger::error('queue job failed: ' . $e->getMessage(), ['id' => $id, 'class' => $class, 'retry' => $retry]);
            return ['id' => $id, 'class' => $class, 'status' => $retry ? 'retrying' : 'failed', 'error' => $e->getMessage()];
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function run(int $maxJobs = 0, int $sleepMs = 500): array
    {
        $processed = [];
        while ($maxJobs <= 0 || count($processed) < $maxJobs) {
            $result = $this->runOnce($maxJobs > 0 ? 0 : 2);
            if ($result === null) {
                if ($maxJobs > 0) {
                    break;
                }
                usleep(max(0, $sleepMs) * 1000);
                continue;
            }
            $processed[] = $result;
        }
        return $processed;
    }
}

<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Support\Logger;
use App\Support\RedisClient;

/**
 * Redis 队列（P2 A-08）
 * 结构：
 *  - csd:q:ready   List  待执行 job id
 *  - csd:q:delayed ZSet  延迟执行 job id（score=available_at）
 *  - csd:q:dead    List  死信 job id
 *  - csd:q:job:{id} String job JSON
 *  - csd:q:stats   Hash  计数器
 * 支持延迟、重试退避、死信与状态查询。
 */
final class Queue
{
    private const PREFIX = 'csd:q:';
    private const JOB_TTL = 604800; // 7 天保留状态便于排查

    private string $prefix;

    public function __construct(string $prefix = self::PREFIX)
    {
        $this->prefix = $prefix;
    }

    public function push(string $jobClass, array $payload = [], int $delay = 0, int $maxAttempts = 3): string
    {
        $redis = RedisClient::connection();
        $id = bin2hex(random_bytes(8));
        $now = time();
        $job = [
            'id' => $id,
            'class' => $jobClass,
            'payload' => $payload,
            'attempts' => 0,
            'max_attempts' => max(1, $maxAttempts),
            'status' => 'queued',
            'available_at' => $now + max(0, $delay),
            'error' => '',
            'result' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $redis->setex($this->jobKey($id), self::JOB_TTL, (string)json_encode($job, JSON_UNESCAPED_UNICODE));
        if ($delay > 0) {
            $redis->zAdd($this->prefix . 'delayed', $now + $delay, $id);
        } else {
            $redis->lPush($this->prefix . 'ready', $id);
        }
        $redis->hIncrBy($this->prefix . 'stats', 'pushed', 1);
        return $id;
    }

    public function promoteDelayed(): int
    {
        $redis = RedisClient::connection();
        $now = time();
        $ids = $redis->zRangeByScore($this->prefix . 'delayed', '-inf', (string)$now);
        $count = 0;
        foreach ($ids as $id) {
            $job = $this->getJob((string)$id);
            $redis->zRem($this->prefix . 'delayed', (string)$id);
            if ($job !== null && ($job['status'] ?? '') === 'queued') {
                $redis->lPush($this->prefix . 'ready', (string)$id);
                $count++;
            }
        }
        return $count;
    }

    public function pop(int $timeout = 0): ?array
    {
        $this->promoteDelayed();
        $redis = RedisClient::connection();
        $id = null;
        if ($timeout > 0) {
            $item = $redis->blPop([$this->prefix . 'ready'], $timeout);
            if (is_array($item) && isset($item[1])) {
                $id = (string)$item[1];
            }
        } else {
            $popped = $redis->rPop($this->prefix . 'ready');
            if (is_string($popped) && $popped !== '') {
                $id = $popped;
            }
        }
        if ($id === null) {
            return null;
        }
        $job = $this->getJob($id);
        if ($job === null) {
            return null;
        }
        $job['status'] = 'reserved';
        $job['updated_at'] = time();
        $this->saveJob($job);
        return $job;
    }

    public function complete(array $job, mixed $result = null): void
    {
        $job['status'] = 'done';
        $job['result'] = $result;
        $job['error'] = '';
        $job['updated_at'] = time();
        $this->saveJob($job);
        RedisClient::connection()->hIncrBy($this->prefix . 'stats', 'completed', 1);
    }

    public function fail(array $job, string $error): bool
    {
        $redis = RedisClient::connection();
        $job['attempts'] = (int)($job['attempts'] ?? 0) + 1;
        $job['error'] = $error;
        $job['updated_at'] = time();
        if ($job['attempts'] >= (int)($job['max_attempts'] ?? 3)) {
            $job['status'] = 'failed';
            $this->saveJob($job);
            $redis->lPush($this->prefix . 'dead', (string)$job['id']);
            $redis->hIncrBy($this->prefix . 'stats', 'failed', 1);
            \App\Support\Metrics::recordQueueDead((string)($job['class'] ?? ''), (string)$job['id'], $error);
            return false;
        }
        $backoff = min(3600, (int)pow(2, $job['attempts']) * 10);
        $job['status'] = 'queued';
        $job['available_at'] = time() + $backoff;
        $this->saveJob($job);
        $redis->zAdd($this->prefix . 'delayed', $job['available_at'], (string)$job['id']);
        $redis->hIncrBy($this->prefix . 'stats', 'retried', 1);
        return true;
    }

    public function getJob(string $id): ?array
    {
        $raw = RedisClient::connection()->get($this->jobKey($id));
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $job = json_decode($raw, true);
        return is_array($job) ? $job : null;
    }

    public function status(string $id): ?array
    {
        return $this->getJob($id);
    }

    /** @return array<string,mixed> */
    public function stats(): array
    {
        $redis = RedisClient::connection();
        $counters = $redis->hGetAll($this->prefix . 'stats');
        return [
            'ready' => (int)$redis->lLen($this->prefix . 'ready'),
            'delayed' => (int)$redis->zCard($this->prefix . 'delayed'),
            'dead' => (int)$redis->lLen($this->prefix . 'dead'),
            'counters' => is_array($counters) ? $counters : [],
        ];
    }

    /** 仅用于测试/维护：清空队列命名空间。 */
    public function purge(): void
    {
        $redis = RedisClient::connection();
        $keys = $redis->keys($this->prefix . '*');
        foreach ($keys as $key) {
            $redis->del((string)$key);
        }
    }

    private function jobKey(string $id): string
    {
        return $this->prefix . 'job:' . $id;
    }

    private function saveJob(array $job): void
    {
        RedisClient::connection()->setex(
            $this->jobKey((string)$job['id']),
            self::JOB_TTL,
            (string)json_encode($job, JSON_UNESCAPED_UNICODE)
        );
    }
}

<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 基于 Redis 的固定窗口限流（P0 S-14 收敛）
 */
final class RateLimiter
{
    public static function allow(string $scope, string $identity, int $max = 10, int $window = 60): bool
    {
        try {
            $redis = RedisClient::connection();
            $key = 'sec:rl:' . $scope . ':' . md5($identity);
            $count = (int)$redis->incr($key);
            if ($count === 1) {
                $redis->expire($key, $window);
            }
            return $count <= $max;
        } catch (\Throwable $e) {
            Logger::error('rate_limit error: ' . $e->getMessage());
            return true;
        }
    }

    public static function reset(string $scope, string $identity): void
    {
        try {
            RedisClient::connection()->del('sec:rl:' . $scope . ':' . md5($identity));
        } catch (\Throwable $e) {
            // ignore
        }
    }
}

<?php
declare(strict_types=1);

namespace App\Support;

use Redis;
use RuntimeException;

/**
 * 统一 Redis 连接（P2 A-02/A-08）
 */
final class RedisClient
{
    private static ?Redis $connection = null;

    public static function connection(): Redis
    {
        if (self::$connection instanceof Redis) {
            try {
                if (self::$connection->ping() !== false) {
                    return self::$connection;
                }
            } catch (\Throwable $e) {
                self::$connection = null;
            }
        }
        if (!extension_loaded('redis')) {
            throw new RuntimeException('redis extension is not enabled');
        }
        $redis = new Redis();
        $host = (string)Config::get('redis_host', '127.0.0.1');
        $port = (int)Config::get('redis_port', 6379);
        $password = (string)Config::get('redis_password', '');
        if (!$redis->connect($host, $port, 2.0)) {
            throw new RuntimeException('redis connect failed');
        }
        if ($password !== '' && !$redis->auth($password)) {
            throw new RuntimeException('redis auth failed');
        }
        self::$connection = $redis;
        return $redis;
    }

    public static function reset(): void
    {
        self::$connection = null;
    }
}

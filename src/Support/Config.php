<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 集中配置读取（P2 A-02）
 * 优先级：环境变量 > private/config.php / private/db.php > 默认值。
 */
final class Config
{
    /** @var array<string,mixed>|null */
    private static ?array $app = null;
    /** @var array<string,mixed>|null */
    private static ?array $db = null;

    public static function reload(): void
    {
        self::$app = null;
        self::$db = null;
        Settings::reload();
    }

    /** @return array<string,mixed> */
    public static function app(): array
    {
        if (self::$app === null) {
            $file = CSD_PRIVATE_PATH . '/config.php';
            $cfg = is_file($file) ? require $file : [];
            self::$app = is_array($cfg) ? $cfg : [];
        }
        return self::$app;
    }

    public static function get(string $name, mixed $default = null): mixed
    {
        $envMap = [
            'app_key' => 'CLOUD_APP_KEY',
            'api_token' => 'CLOUD_API_TOKEN',
            'pay_key' => 'CLOUD_PAY_KEY',
            'redis_host' => 'CLOUD_REDIS_HOST',
            'redis_port' => 'CLOUD_REDIS_PORT',
            'redis_password' => 'CLOUD_REDIS_PASSWORD',
        ];
        $envName = $envMap[$name] ?? strtoupper($name);
        $env = getenv($envName);
        if ($env !== false && $env !== '') {
            return $env;
        }
        $cfg = self::app();
        if (in_array($name, ['redis_host', 'redis_port', 'redis_password'], true)) {
            $map = ['redis_host' => 'host', 'redis_port' => 'port', 'redis_password' => 'password'];
            $key = $map[$name];
            $settingsRedis = Settings::get('redis_pz', []);
            if (is_array($settingsRedis) && isset($settingsRedis[$key]) && $settingsRedis[$key] !== '') {
                return $settingsRedis[$key];
            }
            if (isset($cfg['redis'][$key])) {
                return $cfg['redis'][$key];
            }
        }
        if (isset($cfg[$name])) {
            return $cfg[$name];
        }
        $settings = Settings::all();
        if ($name === 'app_key' && isset($settings['app_key'])) {
            return $settings['app_key'];
        }
        return $default;
    }

    /** @return array<string,mixed> */
    public static function db(): array
    {
        if (self::$db === null) {
            $file = CSD_PRIVATE_PATH . '/db.php';
            $cfg = is_file($file) ? require $file : [];
            self::$db = is_array($cfg) ? $cfg : [];
        }
        return self::$db;
    }

    public static function env(): string
    {
        if (CSD_ENV !== 'prod') {
            return CSD_ENV;
        }
        return (string)self::get('env', 'prod');
    }

    public static function isProduction(): bool
    {
        return !in_array(self::env(), ['local', 'dev', 'testing', 'test'], true);
    }
}

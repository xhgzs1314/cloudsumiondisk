<?php
/**
 * 统一引导（P2 A-02）
 *
 * 唯一入口：public/index.php。职责：
 *  - 定义根路径常量与环境
 *  - 注册 App\ 自动加载（src/）
 *  - 加载 composer vendor 自动加载（AWS SDK / PHPMailer 等）
 *  - 加载集中配置（private/config.php、private/db.php、private/settings.php）
 *  - 注册集中错误/异常处理与日志
 *  - 统一时区、编码与基础安全响应头
 */
declare(strict_types=1);

if (defined('CSD_BOOTSTRAPPED')) {
    return;
}
define('CSD_BOOTSTRAPPED', true);
define('CSD_ROOT', __DIR__);
define('CSD_STORAGE_PATH', __DIR__ . '/storage');
define('CSD_PUBLIC_PATH', __DIR__ . '/public');
define('CSD_PRIVATE_PATH', __DIR__ . '/private');
define('CSD_ENV', getenv('CSD_ENV') !== false && getenv('CSD_ENV') !== '' ? getenv('CSD_ENV') : 'prod');
if (!defined('CSD_TEST_HARNESS')) {
    define('CSD_TEST_HARNESS', false);
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
date_default_timezone_set('Asia/Shanghai');
mb_internal_encoding('UTF-8');

// PSR-4 轻量自动加载：App\ => src/
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = CSD_ROOT . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

if (is_file(CSD_ROOT . '/vendor/autoload.php')) {
    require_once CSD_ROOT . '/vendor/autoload.php';
}
require_once CSD_ROOT . '/src/helpers.php';

\App\Support\ErrorHandler::register();
\App\Support\Metrics::boot();

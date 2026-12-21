<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 集中错误与异常处理（P2 A-02/A-09）
 * - 所有 PHP 错误写日志，不向客户端泄露路径/SQL
 * - 未捕获异常：CLI 输出到 stderr；HTTP 返回 500（优先渲染 views 错误页）
 */
final class ErrorHandler
{
    public static function register(): void
    {
        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function handleError(int $errno, string $errstr, string $errfile = '', int $errline = 0): bool
    {
        if (!(error_reporting() & $errno)) {
            return false;
        }
        Logger::warning($errstr, ['errno' => $errno, 'file' => $errfile, 'line' => $errline]);
        Metrics::recordPhpEvent('warning');
        // 不在页面泄露；仍让 PHP 内部逻辑继续（除非调用方显式检查）
        return true;
    }

    public static function handleException(\Throwable $e): void
    {
        $status = 500;
        if ($e instanceof \App\Http\HttpException) {
            $status = $e->getStatusCode();
        }
        Logger::error($e->getMessage(), [
            'type' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'status' => $status,
        ]);
        if ($status >= 500) {
            Metrics::recordPhpEvent('fatal');
        }
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, '[' . get_class($e) . '] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL);
            exit(1);
        }
        if ($e instanceof \App\Http\HttpException) {
            foreach ($e->getHeaders() as $name => $value) {
                header($name . ': ' . $value);
            }
            if ($status >= 300 && $status < 400) {
                http_response_code($status);
                exit;
            }
            $wantsJson = self::wantsJson();
            if ($wantsJson) {
                http_response_code($status);
                header('Content-Type: application/json; charset=utf-8');
                $message = $e->getMessage() !== '' ? $e->getMessage() : 'request failed';
                echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
        self::renderHttpError($status, $e);
    }

    private static function wantsJson(): bool
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        if (str_starts_with($path, '/apicommand/') || str_starts_with($path, '/upload/')
            || in_array($path, ['/files/updatepz.php', '/calllog.php', '/callreg.php'], true)) {
            return true;
        }
        $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
        $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
        return str_contains($accept, 'application/json') || str_contains($contentType, 'application/json');
    }

    public static function handleShutdown(): void
    {
        $err = error_get_last();
        if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        Logger::error('Fatal: ' . $err['message'], ['file' => $err['file'], 'line' => $err['line']]);
        Metrics::recordPhpEvent('fatal');
        if (PHP_SAPI !== 'cli' && !headers_sent() && http_response_code() < 400) {
            self::renderHttpError(500, null, true);
        }
    }

    public static function renderHttpError(int $status, ?\Throwable $e = null, bool $fatal = false): void
    {
        if (headers_sent()) {
            return;
        }
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $view = CSD_ROOT . '/views/pages/errors/' . ($status === 403 ? '403' : ($status === 404 ? '404' : '500')) . '.php';
        if (is_file($view) && class_exists(\App\Support\View::class)) {
            try {
                echo \App\Support\View::renderPage($status === 403 ? 'errors/403' : ($status === 404 ? 'errors/404' : 'errors/500'), [
                    'pageTitle' => $status === 403 ? '无权调阅 · 云岚档案局' : ($status === 404 ? '卷宗未找到 · 云岚档案局' : '档案室暂不可用 · 云岚档案局'),
                ], 'public');
                return;
            } catch (\Throwable $renderError) {
                Logger::error('error view render failed: ' . $renderError->getMessage());
            }
        }
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>错误</title></head><body><h1>'
            . ($status === 403 ? '无权调阅' : ($status === 404 ? '卷宗未找到' : '档案室暂不可用'))
            . '</h1></body></html>';
    }
}

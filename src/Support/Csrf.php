<?php
declare(strict_types=1);

namespace App\Support;

use App\Http\HttpException;

/**
 * CSRF 防护（P2 安全尾项：Cookie 会话写操作强制校验）
 */
final class Csrf
{
    public static function token(): string
    {
        Session::start();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['csrf_token'];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . Security::h(self::token()) . '">';
    }

    public static function verify(?string $token): bool
    {
        $expected = self::token();
        return is_string($token) && $token !== '' && hash_equals($expected, $token);
    }

    public static function require(): void
    {
        $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!self::verify(is_string($token) ? $token : null)) {
            throw new HttpException(403, 'CSRF 校验失败，请刷新页面后重试');
        }
    }

    /**
     * 对同源请求做 Origin/Referer 校验（用于 token 鉴权的 API 辅助防护）。
     */
    public static function sameOrigin(): bool
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '') {
            return true;
        }
        $source = $origin !== '' ? $origin : $referer;
        if ($source === '') {
            return true; // 非浏览器客户端（token 鉴权）
        }
        $sourceHost = parse_url($source, PHP_URL_HOST);
        $sourcePort = parse_url($source, PHP_URL_PORT);
        $expectedHost = $host;
        if ($sourcePort) {
            $expectedHost .= ':' . $sourcePort;
        }
        return $sourceHost !== null && ($sourceHost . ($sourcePort ? ':' . $sourcePort : '')) === $host;
    }
}

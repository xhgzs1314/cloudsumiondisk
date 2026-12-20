<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 输出编码与下载响应头工具（P0 S-13 收敛）
 */
final class Security
{
    public static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function clientIp(): string
    {
        return isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR'] !== ''
            ? (string)$_SERVER['REMOTE_ADDR']
            : '0.0.0.0';
    }

    public static function safeFilename(string $name): string
    {
        $name = str_replace(["\r", "\n", "\0", '"', '\\', '/', ';'], '', $name);
        $name = trim($name);
        return $name === '' ? 'download' : mb_substr($name, 0, 180);
    }

    public static function contentDisposition(string $name): string
    {
        $fallback = self::safeFilename($name);
        return 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }

    public static function userAgent(): string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        return is_string($ua) ? substr($ua, 0, 500) : '';
    }
}

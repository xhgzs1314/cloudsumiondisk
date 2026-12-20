<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 输入校验白名单（P2 A-06）
 */
final class Validator
{
    public static function uid(string $uid): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]{1,64}$/', $uid);
    }

    public static function adminPath(string $path): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]{1,32}$/', $path);
    }

    public static function fileName(string $name): bool
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F\/\\\\]/', $name)) {
            return false;
        }
        return basename($name) === $name && $name !== '.' && $name !== '..';
    }

    public static function fileNameNormalize(string $name): string
    {
        $name = str_replace(["\r", "\n", "\0"], '', $name);
        $name = basename(str_replace('\\', '/', $name));
        return trim($name);
    }

    public static function orderNo(string $no): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]{1,64}$/', $no);
    }

    public static function dateTime(string $value): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value);
    }

    public static function email(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function safeRelativeAsset(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || $value === 'null') {
            return true;
        }
        if (preg_match('/^\s*(javascript|data|vbscript):/i', $value)) {
            return false;
        }
        if (preg_match('/[\r\n"\'<>]/', $value)) {
            return false;
        }
        return true;
    }
}

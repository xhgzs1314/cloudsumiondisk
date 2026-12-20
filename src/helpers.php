<?php
/**
 * 模板辅助函数（P2 A-05）
 */
declare(strict_types=1);

use App\Support\Csrf;
use App\Support\Security;
use App\Support\View;

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return Security::h($value);
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return Csrf::field();
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        return Csrf::token();
    }
}

if (!function_exists('view_partial')) {
    /** @param array<string,mixed> $data */
    function view_partial(string $name, array $data = []): void
    {
        echo View::partial($name, $data);
    }
}

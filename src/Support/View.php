<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 轻量模板渲染（P2 A-05）：views/layouts + views/partials + views/pages
 */
final class View
{
    /** @param array<string,mixed> $data */
    public static function partial(string $name, array $data = []): string
    {
        $file = CSD_ROOT . '/views/partials/' . $name . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('partial not found: ' . $name);
        }
        return self::capture($file, $data);
    }

    /** @param array<string,mixed> $data */
    public static function renderPage(string $template, array $data = [], string $layout = 'public'): string
    {
        $pageFile = CSD_ROOT . '/views/pages/' . $template . '.php';
        $layoutFile = CSD_ROOT . '/views/layouts/' . $layout . '.php';
        if (!is_file($pageFile)) {
            throw new \RuntimeException('view not found: ' . $template);
        }
        if (!is_file($layoutFile)) {
            throw new \RuntimeException('layout not found: ' . $layout);
        }
        $data['content'] = self::capture($pageFile, $data);
        return self::capture($layoutFile, $data);
    }

    /** @param array<string,mixed> $data */
    public static function page(string $template, array $data = [], string $layout = 'public', int $status = 200): never
    {
        $html = self::renderPage($template, $data, $layout);
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function capture(string $file, array $data): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__data): void {
                extract($__data, EXTR_SKIP);
                require $__file;
            })($file, $data);
            return (string)ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
    }
}

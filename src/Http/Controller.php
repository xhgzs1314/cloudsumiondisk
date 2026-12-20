<?php
declare(strict_types=1);

namespace App\Http;

use App\Support\View;

/**
 * 控制器基类（P2 A-01/A-05/A-06）：只做参数编排与响应，不写 SQL。
 */
abstract class Controller
{
    /** @param array<string,mixed> $data */
    protected function view(string $template, array $data = [], string $layout = 'public', int $status = 200): never
    {
        View::page($template, $data, $layout, $status);
    }

    /** @param array<string,mixed> $data */
    protected function render(string $template, array $data = [], string $layout = 'public'): string
    {
        return View::renderPage($template, $data, $layout);
    }

    protected function notice(string $message, string $location, string $type = 'error', string $extraScript = ''): never
    {
        $this->view('notice', [
            'pageTitle' => '操作结果 · CloudSumionDisk',
            'message' => $message,
            'location' => $location,
            'type' => $type,
            'extraScript' => $extraScript,
        ], 'public');
    }
}

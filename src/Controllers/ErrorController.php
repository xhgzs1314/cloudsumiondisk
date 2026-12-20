<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;

final class ErrorController extends Controller
{
    public function notFound(Request $request): void
    {
        $this->view('errors/404', [
            'pageTitle' => '卷宗未找到 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'ARCHIVE NOT FOUND',
            'footerBrand' => '云岚档案局 · ARCHIVE NOT FOUND',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public', 200);
    }

    public function forbidden(Request $request): void
    {
        $this->view('errors/403', [
            'pageTitle' => '无权调阅 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'ARCHIVE ACCESS DENIED',
            'footerBrand' => '云岚档案局 · ARCHIVE ACCESS DENIED',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public', 200);
    }

    public function serverError(Request $request): void
    {
        $this->view('errors/500', [
            'pageTitle' => '档案室暂不可用 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'ARCHIVE TEMPORARILY UNAVAILABLE',
            'footerBrand' => '云岚档案局 · ARCHIVE TEMPORARILY UNAVAILABLE',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public', 200);
    }
}

<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;

/**
 * API 文档独立页面（P3 F-12）
 */
final class DocsController extends Controller
{
    public function api(Request $request): void
    {
        $this->view('api-docs', [
            'pageTitle' => 'API 文档 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'API DOCUMENTATION',
            'footerBrand' => '云岚档案局 · API DOCUMENTATION',
            'navLinks' => [
                ['label' => '档案室', 'href' => '/main/index.php'],
                ['label' => 'API 文档', 'href' => '/api-docs.php', 'current' => true],
                ['label' => '控制台', 'href' => '/console/pannel.php'],
            ],
            'headerHtml' => '<a class="ui-btn ui-btn--sm" href="/console/login.php">登录获取凭证</a>',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public');
    }
}

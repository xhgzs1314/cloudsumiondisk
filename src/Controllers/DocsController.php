<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;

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
                ['label' => '多匙指南', 'href' => '/multikey-docs.php'],
                ['label' => '控制台', 'href' => '/console/pannel.php'],
            ],
            'headerHtml' => '<a class="ui-btn ui-btn--sm" href="/console/login.php">登录获取凭证</a>',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public');
    }

    public function multiKey(Request $request): void
    {
        $this->view('multikey-docs', [
            'pageTitle' => '多匙接入开发指南 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'MULTIKEY GUIDE',
            'footerBrand' => '云岚档案局 · MULTIKEY GUIDE',
            'navLinks' => [
                ['label' => '档案室', 'href' => '/main/index.php'],
                ['label' => 'API 文档', 'href' => '/api-docs.php'],
                ['label' => '多匙指南', 'href' => '/multikey-docs.php', 'current' => true],
                ['label' => '控制台', 'href' => '/console/pannel.php'],
            ],
            'headerHtml' => '<a class="ui-btn ui-btn--sm" href="/console/login.php">登录获取凭证</a>',
            'bodyClass' => 'ui-page',
            'pageScripts' => [],
        ], 'public');
    }

    /**
     * 多匙参考实现下载（白名单，Web 根外源码，不暴露目录结构）。
     * type=python：单文件 multikey_client.py；type=rust：Rust 源码包 zip；type=all：全部示例 zip。
     */
    public function downloadExample(Request $request): void
    {
        $type = trim((string)$request->query('type', ''));
        $base = realpath(CSD_ROOT . '/examples/multikey');
        $python = realpath((string)$base . '/python/multikey_client.py');
        $rust = [
            'Cargo.toml' => realpath((string)$base . '/rust/Cargo.toml'),
            'Cargo.lock' => realpath((string)$base . '/rust/Cargo.lock'),
            'src/main.rs' => realpath((string)$base . '/rust/src/main.rs'),
        ];
        if ($base === false || $python === false || !is_file($python)) {
            Response::json(['success' => false, 'message' => '示例文件暂不可用'], 404);
        }
        foreach ($rust as $path) {
            if ($path === false || !is_file($path)) {
                Response::json(['success' => false, 'message' => '示例文件暂不可用'], 404);
            }
        }
        if ($type === 'python') {
            $content = (string)file_get_contents($python);
            Response::fileStreamHeaders('multikey_client.py', strlen($content));
            header('Content-Type: text/x-python; charset=utf-8');
            echo $content;
            exit;
        }
        if ($type === 'rust' || $type === 'all') {
            $entries = [];
            if ($type === 'rust') {
                foreach ($rust as $name => $path) {
                    $entries['multikey-example-rust/' . $name] = (string)$path;
                }
                $fileName = 'multikey-example-rust.zip';
            } else {
                $entries['python/multikey_client.py'] = $python;
                foreach ($rust as $name => $path) {
                    $entries['rust/' . $name] = (string)$path;
                }
                $fileName = 'multikey-examples.zip';
            }
            $tmp = tempnam(sys_get_temp_dir(), 'mkdl');
            if ($tmp === false) {
                Response::json(['success' => false, 'message' => '打包失败，请稍后再试'], 500);
            }
            $zip = new \ZipArchive();
            if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                @unlink($tmp);
                Response::json(['success' => false, 'message' => '打包失败，请稍后再试'], 500);
            }
            foreach ($entries as $name => $path) {
                $zip->addFile($path, $name);
            }
            $zip->close();
            $size = (int)filesize($tmp);
            Response::fileStreamHeaders($fileName, $size);
            header('Content-Type: application/zip');
            readfile($tmp);
            @unlink($tmp);
            exit;
        }
        Response::json(['success' => false, 'message' => '示例不存在'], 404);
    }
}

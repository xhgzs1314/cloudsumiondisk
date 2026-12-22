<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Support\Crypto;

/**
 * 公共档案室 / 落地页（P2 A-05 视图 + A-03 仓储）
 */
final class MainController extends Controller
{
    public function index(Request $request): void
    {
        $this->renderHall();
    }

    public function renderHall(): never
    {
        $fileRows = (new FileRepository())->listPublicRecent(200);
        $dirRows = (new DirectoryRepository())->listRecent(20);
        $usedMb = 0.0;
        foreach ($fileRows as $f) {
            $usedMb += (float)($f['sizes'] ?? 0);
        }
        $capacityMb = 20480.0;
        $usedPct = min(100, round($usedMb / $capacityMb * 100, 1));
        foreach ($fileRows as &$row) {
            $row['enc_id'] = Crypto::encodeId((string)$row['id']);
        }
        unset($row);
        $remainingText = '登录查看';
        try {
            $viewer = \App\Support\Session::consoleUid();
            if ($viewer !== null) {
                $user = (new \App\Repositories\UserRepository())->findById($viewer);
                if ($user !== null) {
                    $remainingGb = max(0.0, (float)($user['rate'] ?? 0) - (float)($user['rated'] ?? 0));
                    $remainingText = $remainingGb >= 1
                        ? number_format($remainingGb, 2, '.', '') . ' GB'
                        : number_format($remainingGb * 1024, 0) . ' MB';
                }
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                \App\Support\Session::writeClose();
            }
        } catch (\Throwable $e) {
            $remainingText = '—';
        }
        $this->view('home', [
            'pageTitle' => '档案室 · Cloudsumion Archive',
            'brandName' => '云岚档案局',
            'brandSub' => 'ARCHIVE HALL',
            'footerBrand' => '云岚档案局 · ARCHIVE HALL',
            'navLinks' => [
                ['label' => '档案室', 'href' => '/main/index.php', 'current' => true],
                ['label' => '归档', 'href' => '/console/upload.php'],
                ['label' => '交付', 'href' => '/console/shares.php'],
                ['label' => '控制台', 'href' => '/console/pannel.php'],
                ['label' => 'API 文档', 'href' => '/api-docs.php'],
            ],
            'headerHtml' => '<button class="ui-icon-btn" type="button" id="switch_language_choose_ili8_id" aria-label="切换语言" title="切换语言">中/EN</button>'
                . '<a class="ui-btn ui-btn--sm ui-btn--ghost" href="/console/pannel.php">控制台</a>'
                . '<a class="ui-btn ui-btn--sm" href="/console/upload.php">归档文件</a>',
            'fileRows' => $fileRows,
            'dirRows' => $dirRows,
            'usedMb' => $usedMb,
            'capacityMb' => $capacityMb,
            'usedPct' => $usedPct,
            'remainingText' => $remainingText,
            'dbError' => '',
            'locale' => 'zh',
            'pageScripts' => ['/ast/language.js'],
            'bodyClass' => 'ui-page',
        ], 'public');
    }
}

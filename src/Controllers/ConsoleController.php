<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\HttpException;
use App\Http\Request;
use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\MultiKeyRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\MultiKeyService;
use App\Services\QuotaService;
use App\Services\ShareService;
use App\Support\Crypto;
use App\Support\Session;
use App\Support\Settings;

/**
 * 控制台（Workbench）页面控制器（P2 A-01/A-05/A-06）
 * 鉴权由路由 middleware=console 统一完成（Session::requireConsole）。
 */
final class ConsoleController extends Controller
{
    private function uid(Request $request): string
    {
        $uid = (string)$request->attribute('uid', '');
        if ($uid === '') {
            throw new HttpException(302, '', ['Location' => '/console/login.php']);
        }
        return $uid;
    }

    /**
     * @return array<string,mixed>
     */
    private function context(Request $request, string $uid): array
    {
        $dirRepo = new DirectoryRepository();
        $cookieKey = $uid . '_pan';
        $setCookie = static function (string $value) use ($cookieKey): void {
            setcookie($cookieKey, $value, [
                'expires' => 0,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
            ]);
            $_COOKIE[$cookieKey] = $value;
        };
        $pathid = '/';
        $pathname = 'root';
        $lastfolderpathid = '/';
        if ($request->isPost() && $request->post('pathid') !== null && $request->post('pathname') !== null) {
            $postPath = (string)$request->post('pathid');
            $postName = (string)$request->post('pathname');
            if ($postPath === '@left-back' && $postName === '@left-back') {
                $cookiePath = (string)($request->cookie($cookieKey, '/') ?? '/');
                $dir = $cookiePath !== '/' ? $dirRepo->findOwned($uid, $cookiePath) : null;
                $pathid = $dir !== null ? (string)($dir['dicfrom'] ?? '/') : '/';
                if ($pathid === '' || $pathid === null) {
                    $pathid = '/';
                }
                $setCookie($pathid);
            } elseif ($dirRepo->isOwnedOrRoot($uid, $postPath)) {
                $pathid = $postPath;
                $pathname = $postName;
                $setCookie($pathid);
            } else {
                $setCookie('/');
            }
        } else {
            // 旧控制台约定：导航后回到根目录，子目录通过 POST 进入
            $setCookie('/');
        }
        $tokenEnc = AuthService::sessionEncryptedToken($uid);
        Session::writeClose();
        return [
            'uid' => $uid,
            'useridfromphp' => $uid,
            'pathid' => $pathid,
            'pathname' => $pathname,
            'lastfolderpathid' => $lastfolderpathid,
            'session_token_enc' => $tokenEnc,
            'enc_uid' => Crypto::encodeId($uid),
        ];
    }

    public function pannel(Request $request): void
    {
        if ($request->isPost() && $request->post('redirect') !== null) {
            $redirectMap = [
                'trafficandmore.php' => 'trafficandmore',
                'vips.php' => 'vips',
                'datechar.php' => 'datechar',
                'upload.php' => 'upload',
                'shares.php' => 'shares',
            ];
            $key = (string)$request->post('redirect');
            if (!isset($redirectMap[$key])) {
                http_response_code(400);
                echo 'invalid redirect';
                exit;
            }
            $method = $redirectMap[$key];
            $this->$method($request);
            return;
        }
        $this->overview($request);
    }

    public function legacyIndex(Request $request): void
    {
        $this->pannel($request);
    }

    public function run(Request $request): void
    {
        header('Location: /console/pannel.php', true, 302);
        exit;
    }

    private function overview(Request $request): void
    {
        $uid = $this->uid($request);
        $ctx = $this->context($request, $uid);
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $user = (new UserRepository())->findById($uid);
        $usedMb = 0.0;
        foreach ($fileRepo->listRecent(500) as $row) {
            $usedMb += (float)($row['sizes'] ?? 0);
        }
        $usedGb = $usedMb / 1024;
        $this->view('console/overview', array_merge($ctx, [
            'pageTitle' => '控制台概览 · 云岚档案局',
            'uiTitle' => '控制台概览',
            'uiActive' => '',
            'fileCount' => $fileRepo->count(),
            'dirCount' => $dirRepo->count(),
            'usedGb' => round($usedGb, 2),
            'vipActive' => $user !== null && QuotaService::vipActive($user),
            'pageScripts' => [],
            'bodyClass' => 'ui-page',
        ]), 'app');
    }

    public function upload(Request $request): void
    {
        $uid = $this->uid($request);
        $ctx = $this->context($request, $uid);
        $listing = \App\Services\FileService::listDirectory($uid, $ctx['pathid']);
        $starOnly = (string)$request->query('star', '') === '1';
        if ($starOnly) {
            $listing['files'] = array_values(array_filter(
                $listing['files'],
                static fn (array $file): bool => (int)($file['starred'] ?? 0) === 1
            ));
        }
        $mkRepo = new MultiKeyRepository();
        $mkMap = $mkRepo->activeForFiles(array_map(static fn (array $f): string => (string)$f['id'], $listing['files']));
        $mkViewMap = [];
        foreach ($listing['files'] as &$file) {
            $file['enc_id'] = Crypto::encodeId((string)$file['id']);
            $file['tag_list'] = ($file['tags'] ?? '') !== '' ? explode(',', (string)$file['tags']) : [];
            $file['ext'] = strtolower(pathinfo((string)$file['names'], PATHINFO_EXTENSION));
            $file['remark'] = (string)($file['remark'] ?? '');
            $file['starred'] = (int)($file['starred'] ?? 0);
            $file['hide_in_space'] = (int)($file['hide_in_space'] ?? 0);
            $mkView = isset($mkMap[(string)$file['id']]) ? MultiKeyService::policyView($mkMap[(string)$file['id']]) : null;
            $file['mk'] = $mkView;
            $mkViewMap[(string)$file['enc_id']] = $mkView;
        }
        unset($file);
        $dirRepo = new DirectoryRepository();
        $this->view('console/upload', array_merge($ctx, [
            'pageTitle' => '文件管理 · 云岚档案局',
            'uiTitle' => '文件管理',
            'uiActive' => 'upload',
            'folders' => $listing['folders'],
            'files' => $listing['files'],
            'mkPolicies' => $mkViewMap,
            'starOnly' => $starOnly,
            'allFolders' => $dirRepo->listAllActive($uid),
            'pageScripts' => [
                '/ast/sweetalert/sweetalert2.all.js',
                '/ast/message/message.min.js',
                '/ast/ui/transfer.js',
                '/ast/ui/upload-queue.js',
                '/ast/console-file.js',
                '/ast/ui/preview.js',
                '/ast/ui/console-p3.js',
                '/ast/ui/multikey-client.js',
                '/ast/ui/multikey.js',
            ],
            'bodyClass' => 'ui-page',
        ]), 'app');
    }

    public function shares(Request $request): void
    {
        $uid = $this->uid($request);
        $ctx = $this->context($request, $uid);
        $config = ShareService::readConfig($uid);
        $files = (new FileRepository())->listByOwner($uid);
        foreach ($files as &$file) {
            $file['enc_id'] = Crypto::encodeId((string)$file['id']);
            $file['tag_list'] = ($file['tags'] ?? '') !== '' ? explode(',', (string)$file['tags']) : [];
        }
        unset($file);
        $this->view('console/shares', array_merge($ctx, [
            'pageTitle' => '分享空间管理 · 云岚档案局',
            'uiTitle' => '分享空间管理',
            'uiActive' => 'shares',
            'spaceUrl' => ShareService::spaceUrl($uid),
            'config' => $config['raw'],
            'noticeText' => $config['notice_text'],
            'shareLinks' => ShareService::listLinks($uid),
            'userFiles' => $files,
            'userFolders' => (new DirectoryRepository())->listAllActive($uid),
            'pageScripts' => ['/ast/sweetalert/sweetalert2.all.js', '/ast/ui/console-p3.js'],
            'bodyClass' => 'ui-page',
        ]), 'app');
    }

    public function vips(Request $request): void
    {
        $uid = $this->uid($request);
        $ctx = $this->context($request, $uid);
        $user = (new UserRepository())->findById($uid);
        $vipTime = (string)($user['vip'] ?? '1970-01-01 00:00:00');
        $vipActive = $user !== null && QuotaService::vipActive($user);
        $this->view('console/vips', array_merge($ctx, [
            'pageTitle' => '会员中心 · 云岚档案局',
            'uiTitle' => '会员中心',
            'uiActive' => 'vips',
            'username' => (string)($user['username'] ?? '读者'),
            'vipTime' => $vipTime,
            'vipActive' => $vipActive,
            'pageScripts' => ['/ast/sweetalert/sweetalert2.all.js'],
            'bodyClass' => 'ui-page',
        ]), 'app');
    }

    public function trafficandmore(Request $request): void
    {
        $uid = $this->uid($request);
        $ctx = $this->context($request, $uid);
        $user = (new UserRepository())->findById($uid) ?? [];
        $capacity = (float)($user['capacity'] ?? 0);
        $capacityed = (float)($user['capacityed'] ?? 0);
        $rate = (float)($user['rate'] ?? 0);
        $rated = (float)($user['rated'] ?? 0);
        $this->view('console/traffic', array_merge($ctx, [
            'pageTitle' => '容量与流量 · 云岚档案局',
            'uiTitle' => '容量与流量',
            'uiActive' => 'traffic',
            'capacity' => $capacity,
            'capacityed' => $capacityed,
            'rate' => $rate,
            'rated' => $rated,
            'pctCapacity' => $capacity > 0 ? round($capacityed / $capacity * 100, 2) : 0,
            'pctRate' => $rate > 0 ? round($rated / $rate * 100, 2) : 0,
            'pageScripts' => [],
            'bodyClass' => 'ui-page',
        ]), 'app');
    }

    public function datechar(Request $request): void
    {
        $uid = $this->uid($request);
        $ctx = $this->context($request, $uid);
        $user = (new UserRepository())->findById($uid) ?? [];
        $this->view('console/checkin', array_merge($ctx, [
            'pageTitle' => '每日签到 · 云岚档案局',
            'uiTitle' => '每日签到',
            'uiActive' => 'checkin',
            'rateBg' => round((float)($user['rate'] ?? 0), 2),
            'ratedBg' => round((float)($user['rated'] ?? 0), 2),
            'pageScripts' => ['/ast/sweetalert/sweetalert2.all.js', '/ast/ui/console-p3.js'],
            'bodyClass' => 'ui-page',
        ]), 'app');
    }

    public function set(Request $request): void
    {
        $uid = $this->uid($request);
        $ctx = $this->context($request, $uid);
        $this->view('console/set', array_merge($ctx, [
            'pageTitle' => '账号设置 · 云岚档案局',
            'uiTitle' => '账号设置',
            'uiActive' => 'set',
            'pageScripts' => [],
            'bodyClass' => 'ui-page',
        ]), 'app');
    }
}

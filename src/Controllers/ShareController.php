<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Services\AuthService;
use App\Services\FileService;
use App\Services\ShareService;
use App\Support\Crypto;
use App\Support\Csrf;
use App\Support\Session;

/**
 * 分享落地页（P2 A-01/A-05/A-06）
 */
final class ShareController extends Controller
{
    public function show(Request $request, string $token): void
    {
        $cookieKey = 'share_pan_' . substr(sha1($token), 0, 12);
        $dirRepo = new DirectoryRepository();
        $pathId = '/';
        $uid = Crypto::decryptWithKeyRing($token);
        if ($uid !== '' && $uid !== 'null') {
            if ($request->isPost() && $request->post('pathid') !== null) {
                $postPath = (string)$request->post('pathid');
                if ($postPath === '@left-back') {
                    $cookiePath = (string)($request->cookie($cookieKey, '/') ?? '/');
                    $dir = $cookiePath !== '/' ? $dirRepo->findOwned($uid, $cookiePath) : null;
                    $pathId = $dir !== null ? (string)($dir['dicfrom'] ?? '/') : '/';
                } elseif ($postPath === '' ) {
                    $pathId = '/';
                } elseif ($dirRepo->findOwned($uid, $postPath) !== null) {
                    $pathId = $postPath;
                }
                setcookie($cookieKey, $pathId, [
                    'expires' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
                ]);
            } else {
                $cookiePath = (string)($request->cookie($cookieKey, '/') ?? '/');
                if ($cookiePath !== '/' && $dirRepo->findOwned($uid, $cookiePath) !== null) {
                    $pathId = $cookiePath;
                }
            }
        }
        $pageData = ShareService::sharePageData($token, $pathId);
        if ($pageData === null) {
            throw new \App\Http\HttpException(404, '卷宗未找到');
        }
        $viewerUid = Session::consoleUid();
        $sessionTokenEnc = '';
        $username = '';
        if ($viewerUid !== null) {
            $sessionTokenEnc = AuthService::sessionEncryptedToken($viewerUid);
            $userRow = (new \App\Repositories\UserRepository())->findById($viewerUid);
            $username = (string)($userRow['username'] ?? '云');
            Session::writeClose();
        }
        $headerHtml = $viewerUid === null
            ? '<a class="ui-btn ui-btn--sm" href="/console/login.php">登录</a>'
            : '<span class="ui-avatar" title="' . e($username) . '">' . e(mb_substr($username, 0, 1, 'UTF-8')) . '</span>';
        foreach ($pageData['files'] as &$file) {
            $file['enc_id'] = Crypto::encodeId((string)$file['id']);
        }
        unset($file);
        $baseView = [
            'pageTitle' => $pageData['title'] . ' · 共享卷宗',
            'brandName' => $pageData['head'],
            'brandSub' => 'SHARED DOSSIER',
            'footerBrand' => $pageData['footer'] !== '' ? $pageData['footer'] : ($pageData['head'] . ' · SHARED DOSSIER'),
            'headerHtml' => $headerHtml,
            'bodyClass' => 'ui-page',
            'pageData' => $pageData,
            'encToken' => $token,
            'sessionTokenEnc' => $sessionTokenEnc,
        ];
        $error = '';
        if ($request->isPost() && $request->post('auth_code') !== null) {
            if (!Csrf::verify((string)$request->post('csrf_token', ''))) {
                $error = '页面已过期，请刷新后重试。';
            } else {
                $result = ShareService::verifyPassword($token, (string)$request->post('auth_code'), $pageData);
                if ($result['ok']) {
                    header('Location: /share/' . $token, true, 302);
                    exit;
                }
                $error = $result['error'];
            }
        }
        if (!ShareService::isUnlocked($token, $pageData)) {
            $this->view('share/gate', array_merge($baseView, [
                'pageTitle' => '交付凭证 · ' . $pageData['head'],
                'error' => $error,
                'pageScripts' => [],
            ]), 'public');
            return;
        }
        $this->view('share/list', array_merge($baseView, [
            'pageScripts' => ['/ast/ui/transfer.js', '/ast/godi.js', '/ast/ui/preview.js'],
        ]), 'public');
    }

    /**
     * 分享链接落地页（P3 F-03）：有效期/撤销/密码/权限状态展示。
     */
    public function linkShow(Request $request, string $token): void
    {
        $resolved = ShareService::resolveLink($token);
        $state = $resolved['state'];
        if ($state === 'missing') {
            throw new \App\Http\HttpException(404, '卷宗未找到');
        }
        $viewer = $this->viewerHeader();
        $base = [
            'pageTitle' => ($resolved['name'] ?? '共享链接') . ' · 共享链接',
            'brandName' => '云岚档案局',
            'brandSub' => 'SHARED LINK',
            'footerBrand' => '云岚档案局 · SHARED LINK',
            'headerHtml' => $viewer['html'],
            'viewerUid' => $viewer['uid'],
            'bodyClass' => 'ui-page',
            'state' => $state,
            'token' => $token,
            'error' => '',
            'requires_password' => false,
            'pageScripts' => ['/ast/ui/transfer.js', '/ast/ui/preview.js'],
        ];
        if ($state !== 'active') {
            $message = match ($state) {
                'expired' => '该分享链接已过期，请联系分享者重新生成。',
                'revoked' => '该分享链接已被分享者撤销。',
                default => '分享的文件或目录已被移除，链接不可用。',
            };
            $this->view('share/link', array_merge($base, ['message' => $message]), 'public');
            return;
        }
        $row = $resolved['row'];
        if (!ShareService::linkAccessAllowed($row, $viewer['uid'])) {
            $this->view('share/link', array_merge($base, [
                'state' => 'login_required',
                'requires_password' => false,
                'name' => (string)($resolved['name'] ?? '共享链接'),
                'message' => '该分享仅向已登录用户开放，请先登录后查看。',
            ]), 'public');
            return;
        }
        if (ShareService::linkRequiresPassword($row) && !ShareService::isLinkUnlocked($token, $row)) {
            $error = '';
            if ($request->isPost() && $request->post('link_password') !== null) {
                if (!Csrf::verify((string)$request->post('csrf_token', ''))) {
                    $error = '页面已过期，请刷新后重试。';
                } else {
                    $verify = ShareService::verifyLinkPassword($token, (string)$request->post('link_password'), $row);
                    if ($verify['ok']) {
                        header('Location: /shared/' . $token, true, 302);
                        exit;
                    }
                    $error = $verify['error'];
                }
            }
            $this->view('share/link', array_merge($base, [
                'requires_password' => true,
                'name' => (string)$resolved['name'],
                'row' => $row,
                'error' => $error,
            ]), 'public');
            return;
        }

        ShareService::recordLinkAccess($row);
        $fileData = null;
        $listing = null;
        if ((string)$row['resource_type'] === 'file') {
            $fileData = $resolved['file'];
            $fileData['enc_id'] = Crypto::encodeId((string)$fileData['id']);
        } else {
            $dirId = (string)$request->query('dir', '');
            $listing = ShareService::linkListing($row, $dirId);
            foreach ($listing['files'] as &$file) {
                $file['enc_id'] = Crypto::encodeId((string)$file['id']);
            }
            unset($file);
            $listing['root_name'] = (string)$resolved['name'];
        }
        $this->view('share/link', array_merge($base, [
            'requires_password' => false,
            'name' => (string)$resolved['name'],
            'row' => $row,
            'file' => $fileData,
            'listing' => $listing,
            'canDownload' => strtolower((string)($row['permission'] ?? 'view')) === 'download',
        ]), 'public');
    }

    /**
     * 分享链接下载（P3 F-03）：校验有效期/撤销/密码/权限/范围后流式输出。
     */
    public function linkDownload(Request $request, string $token): void
    {
        $resolved = ShareService::resolveLink($token);
        if ($resolved['state'] !== 'active') {
            $message = match ($resolved['state']) {
                'expired' => '分享链接已过期',
                'revoked' => '分享链接已撤销',
                'missing' => '分享链接不存在',
                default => '分享资源已失效',
            };
            $this->notice($message, '/', 'error');
        }
        $row = $resolved['row'];
        $viewerUid = Session::consoleUid();
        if (!ShareService::linkAccessAllowed($row, $viewerUid)) {
            $this->notice('该分享仅向已登录用户开放，请先登录。', '/shared/' . $token, 'error');
        }
        if (ShareService::linkRequiresPassword($row) && !ShareService::isLinkUnlocked($token, $row)) {
            $this->notice('该分享需要访问密码，请先输入密码。', '/shared/' . $token, 'error');
        }
        if (strtolower((string)($row['permission'] ?? 'view')) !== 'download') {
            $this->notice('该分享仅允许在线查看，未开放下载。', '/shared/' . $token, 'error');
        }
        $fileRepo = new FileRepository();
        $owner = (string)$row['user_id'];
        $file = null;
        if ((string)$row['resource_type'] === 'file' && isset($resolved['file'])) {
            $file = $resolved['file'];
        } else {
            $encFile = (string)$request->query('file', '');
            $rawFileId = Crypto::decodeId($encFile);
            if ($rawFileId !== '') {
                $file = $fileRepo->findOwned($owner, $rawFileId);
            }
        }
        if ($file === null) {
            $this->notice('文件不存在或已删除。', '/shared/' . $token, 'error');
        }
        if (!ShareService::linkAllowsFile($row, $file)) {
            $this->notice('文件不在该分享范围内。', '/shared/' . $token, 'error');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::writeClose();
        }
        $prepared = FileService::prepareLinkDownload($row, $file, $viewerUid);
        if (!$prepared['ok']) {
            $this->notice((string)$prepared['error'], '/shared/' . $token, 'error');
        }
        $size = (int)$prepared['size'];
        $speed = (int)$prepared['speed'];
        Response::fileStreamHeaders((string)$prepared['name'], $size);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $start = microtime(true);
        $sent = 0;
        $throttle = static function (int $chunkBytes, int $totalSent) use ($speed, $start, &$sent): void {
            $sent = $totalSent;
            $elapsed = microtime(true) - $start;
            $expected = $totalSent / max(1, $speed);
            if ($elapsed < $expected) {
                usleep((int)(($expected - $elapsed) * 1e6));
            }
        };
        $target = $prepared['target'];
        $target['storage']->streamToOutput($target['key'], 8192, $throttle);
        exit;
    }

    /** @return array{html:string,uid:?string} */
    private function viewerHeader(): array
    {
        $viewerUid = Session::consoleUid();
        $html = '<a class="ui-btn ui-btn--sm" href="/console/login.php">登录</a>';
        if ($viewerUid !== null) {
            $row = (new \App\Repositories\UserRepository())->findById($viewerUid);
            $username = (string)($row['username'] ?? '云');
            $html = '<span class="ui-avatar" title="' . e($username) . '">' . e(mb_substr($username, 0, 1, 'UTF-8')) . '</span>';
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::writeClose();
        }
        return ['html' => $html, 'uid' => $viewerUid];
    }
}

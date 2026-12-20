<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Repositories\DirectoryRepository;
use App\Services\AuthService;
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
        $baseView = [
            'pageTitle' => $pageData['title'] . ' · 共享卷宗',
            'brandName' => $pageData['head'],
            'brandSub' => 'SHARED DOSSIER',
            'footerBrand' => '云岚档案局 · SHARED DOSSIER',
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
        foreach ($pageData['files'] as &$file) {
            $file['enc_id'] = Crypto::encodeId((string)$file['id']);
        }
        unset($file);
        $this->view('share/list', array_merge($baseView, [
            'pageScripts' => ['/ast/godi.js'],
        ]), 'public');
    }
}

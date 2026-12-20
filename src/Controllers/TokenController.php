<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Support\Session;

/**
 * 兼容旧前端：生成/读取当前会话 token（需已登录控制台）
 */
final class TokenController
{
    public function issue(Request $request): void
    {
        $uid = Session::consoleUid();
        if ($uid === null) {
            \App\Http\Response::json(['success' => false, 'message' => 'error: unauthorized'], 401);
        }
        $token = \App\Services\AuthService::sessionEncryptedToken($uid);
        \App\Http\Response::json(['success' => true, 'token' => $token]);
    }
}

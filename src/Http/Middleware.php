<?php
declare(strict_types=1);

namespace App\Http;

use App\Services\AuditService;
use App\Support\Csrf;
use App\Support\Session;

/**
 * 路由中间件（P2 A-01/A-09）：显式声明、默认拒绝；鉴权/CSRF 失败写审计。
 */
final class Middleware
{
    public static function apply(string $name, Request $request): void
    {
        switch ($name) {
            case 'console':
                $uid = Session::consoleUid();
                if ($uid === null) {
                    AuditService::record('permission_denied', 'route', $request->path(), null, 'console session required');
                    throw new HttpException(302, '', ['Location' => '/console/login.php']);
                }
                $request->setAttribute('uid', $uid);
                return;
            case 'admin':
                if (!Session::adminLogged()) {
                    AuditService::record('permission_denied', 'route', $request->path(), null, 'admin session required');
                    throw new HttpException(302, '', ['Location' => '/admin/login.php']);
                }
                return;
            case 'csrf':
                try {
                    Csrf::require();
                } catch (HttpException $e) {
                    $actor = Session::adminLogged() ? 'admin' : Session::consoleUid();
                    AuditService::record('csrf_denied', 'route', $request->path(), $actor, 'missing or invalid csrf token');
                    throw $e;
                }
                return;
            case 'same-origin':
                if (!Csrf::sameOrigin()) {
                    AuditService::record('origin_denied', 'route', $request->path(), null, 'cross-origin request');
                    throw new HttpException(403, '跨站请求被拒绝');
                }
                return;
            default:
                throw new HttpException(500, 'unknown middleware: ' . $name);
        }
    }
}

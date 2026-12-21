<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\HttpException;
use App\Http\Request;
use App\Services\AuthService;
use App\Support\Session;

/**
 * 仅测试服务器启用（CSD_TEST_HARNESS）的预览路由，用于无头视觉审计。
 * 生产入口未定义 CSD_TEST_HARNESS，访问一律 404。
 */
final class TestHarnessController
{
    private function guard(): void
    {
        if (!defined('CSD_TEST_HARNESS') || CSD_TEST_HARNESS !== true) {
            throw new HttpException(404, '卷宗未找到');
        }
    }

    public function consolePreview(Request $request): void
    {
        $this->guard();
        $page = preg_replace('/[^a-z]/', '', (string)$request->query('page', 'pannel'));
        $allowed = ['upload', 'shares', 'vips', 'trafficandmore', 'datechar', 'pannel', 'search', 'trash', 'orders', 'set'];
        if (!in_array($page, $allowed, true)) {
            $page = 'pannel';
        }
        Session::start();
        $_SESSION['authorized'] = true;
        $_SESSION['expires_at'] = time() + 7200;
        $_SESSION['user_id'] = 'AC2026';
        $_SESSION['session_epoch'] = (int)((new \App\Repositories\UserRepository())->sessionEpoch('AC2026') ?? 0);
        $_SESSION['token'] = AuthService::issueToken('AC2026');
        $_COOKIE['user_key'] = 'AC2026';
        $_COOKIE['user_key2'] = 'archivist';
        $request->setAttribute('uid', 'AC2026');
        $controller = new ConsoleController();
        if ($page === 'pannel') {
            $controller->pannel($request);
            return;
        }
        if (in_array($page, ['search', 'trash', 'orders'], true)) {
            (new \App\Controllers\ConsoleToolController())->{$page}($request);
            return;
        }
        $controller->{$page}($request);
    }

    public function adminPreview(Request $request): void
    {
        $this->guard();
        $page = preg_replace('/[^a-z]/', '', (string)$request->query('page', 'index'));
        $allowed = ['index', 'pzsetting', 'file', 'alluser', 'cdk', 'pay', 'gapwp', 'cdxl', 'monitor'];
        if (!in_array($page, $allowed, true)) {
            $page = 'index';
        }
        $s = preg_replace('/[^a-z]/', '', (string)$request->query('s', ''));
        if ($s !== '') {
            $_GET['s'] = $s;
            $_REQUEST['s'] = $s;
        }
        Session::start();
        $_SESSION['auth_admin_login'] = true;
        $controller = new AdminController();
        $controller->{$page}($request);
    }
}

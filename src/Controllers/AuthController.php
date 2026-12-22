<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Http\Response;
use App\Services\AuthService;
use App\Services\EmailCodeService;
use App\Services\MailService;
use App\Support\Config;
use App\Support\Csrf;
use App\Support\RateLimiter;
use App\Support\Session;
use App\Support\SilentAuth;

/**
 * 登录/注册/登出（用户端 + 馆长端）
 */
final class AuthController extends Controller
{
    private function validApiToken(Request $request): bool
    {
        $token = $request->post('token');
        return is_string($token) && hash_equals((string)Config::get('api_token', ''), $token);
    }

    public function consoleLogin(Request $request): void
    {
        $this->view('console-login', [
            'pageTitle' => '入馆凭证 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'ADMISSION',
            'footerBrand' => '云岚档案局 · ADMISSION',
            'apiToken' => (string)Config::get('api_token', ''),
            'silentToken' => SilentAuth::issue(),
            'bodyClass' => 'ui-page',
            'pageScripts' => ['/ast/language.js', '/ast/ui/silent-auth.js', '/ast/ui/console-login.js'],
        ], 'public');
    }

    public function calllog(Request $request): void
    {
        if (!$request->isPost() || !$this->validApiToken($request)) {
            http_response_code(405);
            exit;
        }
        if (!SilentAuth::verify($request)) {
            $this->notice('人机验证未通过，请刷新页面后重试', '/console/login.php', 'error');
        }
        $ip = $request->ip();
        $result = AuthService::login(
            (string)$request->post('account2', ''),
            (string)$request->post('password2', ''),
            $ip
        );
        if ($result['ok']) {
            $extra = "sessionStorage.setItem('user', " . json_encode($result['uid']) . ");";
            $this->notice($result['message'], $result['redirect'], 'success', $extra);
        }
        $this->notice($result['message'], $result['redirect'], 'error');
    }

    public function callreg(Request $request): void
    {
        if (!$request->isPost() || !$this->validApiToken($request)) {
            http_response_code(404);
            exit;
        }
        if (!Csrf::verify((string)$request->post('csrf_token', ''))) {
            $this->notice('页面已过期，请刷新后重试', '/console/login.php', 'error');
        }
        if (!SilentAuth::verify($request)) {
            $this->notice('人机验证未通过，请刷新页面后重试', '/console/login.php', 'error');
        }
        $result = AuthService::register(
            (string)$request->post('account', ''),
            (string)$request->post('password', ''),
            (string)$request->post('mail', ''),
            $request->ip(),
            (string)$request->post('mail_code', '')
        );
        $this->notice($result['message'], $result['redirect'], $result['ok'] ? 'success' : 'error');
    }

    /**
     * 发送服务端邮箱验证码（P3 F-01）：注册 / 找回密码。
     */
    public function sendEmailCode(Request $request): void
    {
        if (!$request->isPost()) {
            Response::json(['success' => false, 'message' => '请求方法不允许'], 405);
        }
        $payload = $request->json();
        if (!$payload) {
            $payload = $request->allPost();
        }
        if (!Csrf::verify((string)($payload['csrf_token'] ?? ''))) {
            Response::json(['success' => false, 'message' => '页面已过期，请刷新后重试'], 403);
        }
        $result = EmailCodeService::issue(
            (string)($payload['purpose'] ?? 'register'),
            (string)($payload['email'] ?? ''),
            $request->ip()
        );
        $status = $result['ok'] ? 200 : (int)($result['status'] ?? 400);
        $out = ['success' => $result['ok'], 'message' => $result['message']];
        if (isset($result['expires_in'])) {
            $out['expires_in'] = $result['expires_in'];
        }
        if (isset($result['debug_code'])) {
            $out['debug_code'] = $result['debug_code'];
        }
        Response::json($out, $status);
    }

    /**
     * 邮箱验证码重置密码（P3 F-01）。
     */
    public function resetPassword(Request $request): void
    {
        if (!$request->isPost()) {
            http_response_code(405);
            exit;
        }
        if (!Csrf::verify((string)$request->post('csrf_token', ''))) {
            $this->notice('页面已过期，请刷新后重试', '/console/login.php', 'error');
        }
        if (!RateLimiter::allow('password_reset_form', $request->ip(), 20, 3600)) {
            $this->notice('操作过于频繁，请稍后再试', '/console/login.php', 'error');
        }
        if (!SilentAuth::verify($request)) {
            $this->notice('人机验证未通过，请刷新页面后重试', '/console/login.php', 'error');
        }
        $result = AuthService::resetPasswordByEmail(
            (string)$request->post('mail', ''),
            (string)$request->post('mail_code', ''),
            (string)$request->post('new_password', ''),
            $request->ip()
        );
        $this->notice($result['message'], '/console/login.php', $result['ok'] ? 'success' : 'error');
    }

    public function logout(Request $request): void
    {
        Session::start();
        if (!empty($_SESSION['token'])) {
            AuthService::revokeToken((string)$_SESSION['token']);
        }
        Session::logoutConsole();
        $this->redirectTo('/');
    }

    private function redirectTo(string $location): never
    {
        header('Location: ' . $location, true, 302);
        exit;
    }

    public function adminLogin(Request $request): void
    {
        if (Session::adminLogged()) {
            $this->redirectTo('/admin/index.php');
        }
        if ($request->isPost()) {
            $type = (string)$request->post('type', '');
            if ($type === 'pass') {
                $username = (string)$request->post('username', '');
                $password = (string)$request->post('password', '');
                if ($username === '' || $password === '') {
                    $this->redirectTo('/admin/login.php?message=' . rawurlencode('Username or password is empty.'));
                }
                $result = AuthService::adminLogin($username, $password, $request->ip());
                $this->redirectTo($result['redirect']);
            }
            if ($type === 'mail') {
                if (!RateLimiter::allow('admin_login_mail', $request->ip(), 10, 300)) {
                    $this->redirectTo('/admin/login.php?message=' . rawurlencode('too many attempts'));
                }
                $result = MailService::verifyAdminImap();
                if ($result['status'] === 1) {
                    Session::loginAdmin();
                    $this->redirectTo('/admin/login.php?message=ok');
                }
                $this->redirectTo('/admin/login.php?message=' . rawurlencode($result['message']));
            }
        }
        $imapPlugin = extension_loaded('imap');
        $this->view('admin-login', [
            'pageTitle' => '馆长凭证 · 云岚档案局',
            'brandName' => '云岚档案局',
            'brandSub' => 'CURATOR ACCESS',
            'footerBrand' => '云岚档案局 · CURATOR ACCESS',
            'imapPlugin' => $imapPlugin,
            'xFeaks' => $imapPlugin ? MailService::adminLoginChallenge() : '',
            'bodyClass' => 'ui-page',
        ], 'public');
    }

    public function adminLogout(Request $request): void
    {
        Session::logoutAdmin();
        $this->redirectTo('/admin/login.php');
    }
}

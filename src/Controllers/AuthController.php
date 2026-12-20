<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Services\AuthService;
use App\Services\MailService;
use App\Support\Config;
use App\Support\RateLimiter;
use App\Support\Session;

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
            'bodyClass' => 'ui-page',
            'pageScripts' => ['/ast/language.js', '/yhxplus/stable/authgame/auth1.1.js', '/ast/ui/console-login.js'],
        ], 'public');
    }

    public function calllog(Request $request): void
    {
        if (!$request->isPost() || !$this->validApiToken($request)) {
            http_response_code(405);
            exit;
        }
        $ip = $request->ip();
        if (!RateLimiter::allow('login', $ip, 10, 300)) {
            http_response_code(429);
            exit('too many attempts');
        }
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
        $result = AuthService::register(
            (string)$request->post('account', ''),
            (string)$request->post('password', ''),
            (string)$request->post('mail', ''),
            $request->ip()
        );
        $this->notice($result['message'], $result['redirect'], $result['ok'] ? 'success' : 'error');
    }

    public function logout(Request $request): void
    {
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
            'smtpUser' => (string)(\App\Support\Settings::value('setting_mail_array', 'smtp_user', '') ?? ''),
            'bodyClass' => 'ui-page',
        ], 'public');
    }

    public function adminLogout(Request $request): void
    {
        Session::logoutAdmin();
        $this->redirectTo('/admin/login.php');
    }
}

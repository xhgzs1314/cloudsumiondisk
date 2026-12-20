<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\Controller;
use App\Http\Request;
use App\Support\Challenge;
use App\Support\RateLimiter;
use App\Support\Security;

/**
 * 落地页与入馆校验（P2 A-01/A-05；兼容 P0 S-01 算式 HMAC）
 */
final class HomeController extends Controller
{
    public function index(Request $request): void
    {
        $admitted = isset($_COOKIE['auth_robot_index_x']) && $_COOKIE['auth_robot_index_x'] !== '';
        if ($admitted) {
            (new MainController())->renderHall();
            return;
        }
        $error = '';
        $challenge = null;
        if ($request->isPost()) {
            $expression = trim((string)$request->post('auth_code_expression_robot_x', ''));
            $answer = trim((string)$request->post('auth_code_robot_x', ''));
            $signature = trim((string)$request->post('auth_code_signature', ''));
            $allowed = RateLimiter::allow('admission', $request->ip(), 30, 300);
            if ($allowed && Challenge::verify($expression, $answer, $signature)) {
                setcookie('auth_robot_index_x', '1', [
                    'expires' => time() + 3600,
                    'path' => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
                ]);
                header('Location: /', true, 302);
                exit;
            }
            $error = $allowed ? '校验未通过，请重新计算后再试。' : '尝试过于频繁，请稍后再试。';
        }
        if ($challenge === null) {
            $challenge = Challenge::generate(4, 30);
        }
        $this->view('landing', [
            'pageTitle' => '云岚档案局 · Cloudsumion Archive',
            'brandName' => '云岚档案局',
            'brandSub' => 'CLOUDSUMION ARCHIVE',
            'footerBrand' => '云岚档案局 · CLOUDSUMION ARCHIVE',
            'navLinks' => [
                ['label' => '档案目录', 'href' => '#ledger'],
                ['label' => '归档方式', 'href' => '#practice'],
                ['label' => '入馆凭证', 'href' => '#access'],
            ],
            'headerHtml' => '<a class="ui-btn ui-btn--sm" href="#access">进入档案室</a>',
            'challenge' => $challenge,
            'error' => $error,
            'bodyClass' => 'ui-page',
        ], 'public');
    }
}

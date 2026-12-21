<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;
use App\Support\Config;
use App\Support\Logger;
use App\Support\RateLimiter;
use App\Support\RedisClient;
use App\Support\Security;
use App\Support\Validator;

/**
 * 服务端邮箱验证码（P3 F-01）
 * - 验证码只存 Redis（TTL 600s），值为 HMAC 摘要，不存明文
 * - 发送/校验按 IP + 邮箱双维度限流，连续错误 5 次立即作废
 * - 仅测试环境（CSD_TEST_HARNESS）跳过 SMTP 并回传 debug_code 供 E2E 使用
 */
final class EmailCodeService
{
    public const TTL = 600;
    public const MAX_ATTEMPTS = 5;
    private const PURPOSES = ['register', 'reset'];

    /** @return array{ok:bool,message:string,expires_in?:int,debug_code?:string,status?:int} */
    public static function issue(string $purpose, string $email, ?string $ip = null): array
    {
        $purpose = strtolower(trim($purpose));
        $email = strtolower(trim($email));
        $ip = $ip ?? Security::clientIp();
        if (!in_array($purpose, self::PURPOSES, true)) {
            return ['ok' => false, 'message' => '不支持的验证码用途'];
        }
        if (!Validator::email($email)) {
            return ['ok' => false, 'message' => '请输入有效的邮箱地址'];
        }
        if (!RateLimiter::allow('emailcode_ip', $ip, 30, 3600)
            || !RateLimiter::allow('emailcode_mail', $purpose . '|' . $email, 8, 3600)) {
            return ['ok' => false, 'message' => '发送过于频繁，请稍后再试', 'status' => 429];
        }

        // 找回密码不暴露邮箱是否注册：未注册时返回通用成功提示但不落验证码
        if ($purpose === 'reset' && (new UserRepository())->findByEmail($email) === null) {
            AuditService::record('email_code_issue', 'email', $purpose, null, 'unknown email');
            return ['ok' => true, 'message' => '若该邮箱已注册，验证码将发送至邮箱', 'expires_in' => self::TTL];
        }

        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $key = self::key($purpose, $email);
        $payload = [
            'hash' => self::hash($purpose, $email, $code),
            'attempts' => 0,
            'expires_at' => time() + self::TTL,
        ];
        try {
            RedisClient::connection()->setex($key, self::TTL, (string)json_encode($payload));
        } catch (\Throwable $e) {
            Logger::error('email code store failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '验证码服务暂不可用，请稍后再试'];
        }

        $isTestEnv = (defined('CSD_TEST_HARNESS') && CSD_TEST_HARNESS === true)
            || (defined('CSD_ENV') && CSD_ENV === 'testing');
        if ($isTestEnv) {
            AuditService::record('email_code_issue', 'email', $purpose, null, 'test harness email=' . $email);
            return [
                'ok' => true,
                'message' => '验证码已发送（测试环境返回调试码）',
                'expires_in' => self::TTL,
                'debug_code' => $code,
            ];
        }

        $mail = MailService::sendVerificationCode($email, $purpose, $code);
        if (!$mail['ok']) {
            try {
                RedisClient::connection()->del($key);
            } catch (\Throwable $e) {
                // ignore
            }
            return ['ok' => false, 'message' => $mail['message'] !== '' ? $mail['message'] : '验证码发送失败，请稍后再试'];
        }
        AuditService::record('email_code_issue', 'email', $purpose, null, 'sent email=' . $email);
        return ['ok' => true, 'message' => '验证码已发送至邮箱，10 分钟内有效', 'expires_in' => self::TTL];
    }

    /** @return array{ok:bool,message:string} */
    public static function verify(string $purpose, string $email, string $code, ?string $ip = null): array
    {
        $purpose = strtolower(trim($purpose));
        $email = strtolower(trim($email));
        $code = trim($code);
        $ip = $ip ?? Security::clientIp();
        if (!in_array($purpose, self::PURPOSES, true)) {
            return ['ok' => false, 'message' => '不支持的验证码用途'];
        }
        if (!Validator::email($email)) {
            return ['ok' => false, 'message' => '请输入有效的邮箱地址'];
        }
        if (!preg_match('/^\d{6}$/', $code)) {
            return ['ok' => false, 'message' => '验证码格式不正确'];
        }
        if (!RateLimiter::allow('emailcode_verify', $ip . '|' . $email, 12, 600)) {
            return ['ok' => false, 'message' => '验证尝试过于频繁，请稍后再试'];
        }
        $key = self::key($purpose, $email);
        try {
            $redis = RedisClient::connection();
            $raw = $redis->get($key);
        } catch (\Throwable $e) {
            Logger::error('email code read failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '验证码服务暂不可用，请稍后再试'];
        }
        if (!is_string($raw) || $raw === '') {
            return ['ok' => false, 'message' => '验证码不存在或已过期，请重新获取'];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || (int)($data['expires_at'] ?? 0) < time()) {
            $redis->del($key);
            return ['ok' => false, 'message' => '验证码已过期，请重新获取'];
        }
        $attempts = (int)($data['attempts'] ?? 0);
        if ($attempts >= self::MAX_ATTEMPTS) {
            $redis->del($key);
            return ['ok' => false, 'message' => '验证码错误次数过多，请重新获取'];
        }
        $expected = (string)($data['hash'] ?? '');
        if ($expected === '' || !hash_equals($expected, self::hash($purpose, $email, $code))) {
            $data['attempts'] = $attempts + 1;
            $ttl = max(1, (int)$data['expires_at'] - time());
            if ($data['attempts'] >= self::MAX_ATTEMPTS) {
                $redis->del($key);
                AuditService::record('email_code_verify', 'email', $purpose, null, 'attempts exceeded email=' . $email);
                return ['ok' => false, 'message' => '验证码错误次数过多，请重新获取'];
            }
            $redis->setex($key, $ttl, (string)json_encode($data));
            return ['ok' => false, 'message' => '验证码不正确'];
        }
        $redis->del($key);
        AuditService::record('email_code_verify', 'email', $purpose, null, 'success email=' . $email);
        return ['ok' => true, 'message' => '验证通过'];
    }

    private static function key(string $purpose, string $email): string
    {
        return 'csd:emailcode:' . $purpose . ':' . hash('sha256', $email);
    }

    private static function hash(string $purpose, string $email, string $code): string
    {
        $appKey = (string)Config::get('app_key', '');
        return hash_hmac('sha256', $purpose . '|' . $email . '|' . $code, $appKey);
    }
}

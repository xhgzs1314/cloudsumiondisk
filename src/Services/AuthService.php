<?php
declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Repositories\UserRepository;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Logger;
use App\Support\Password;
use App\Support\RateLimiter;
use App\Support\RedisClient;
use App\Support\Security;
use App\Support\Session;
use App\Support\Settings;
use App\Support\Validator;

/**
 * 认证服务（P2 A-06）：用户注册/登录/登出、管理员登录、API token 解析、改密。
 */
final class AuthService
{
    public const API_TOKEN_TTL = 28800;

    /**
     * 用户登录。
     * @return array{ok:bool,message:string,redirect:string,uid:string,username:string}
     */
    public static function login(string $account, string $password, ?string $ip = null): array
    {
        $ip = $ip ?? Security::clientIp();
        if (!RateLimiter::allow('login', $ip, 10, 300)) {
            return ['ok' => false, 'message' => '尝试次数过多，请稍后再试', 'redirect' => '/console/login.php', 'uid' => '', 'username' => ''];
        }
        $account = trim($account);
        $repo = new UserRepository();
        $row = $repo->findByUsername($account);
        if ($row !== null) {
            $pdo = Database::pdo();
            $ok = Password::verifyAndUpgrade($pdo, 'user', 'id', (string)$row['id'], $password, (string)$row['password']);
            if ($ok) {
                Session::loginConsole((string)$row['id'], (string)$row['username']);
                AuditService::record('login', 'user', (string)$row['id'], (string)$row['id'], 'success');
                $redirect = '/console/' . Crypto::encodeId((string)$row['id']);
                return ['ok' => true, 'message' => '登录成功', 'redirect' => $redirect, 'uid' => (string)$row['id'], 'username' => (string)$row['username']];
            }
        }
        AuditService::record('login', 'user', $account, null, 'failed');
        return ['ok' => false, 'message' => '密码错误，登录失败', 'redirect' => '/console/login.php', 'uid' => '', 'username' => ''];
    }

    /**
     * 用户注册。
     * @return array{ok:bool,message:string,redirect:string}
     */
    public static function register(string $username, string $password, string $mail, ?string $ip = null): array
    {
        $ip = $ip ?? Security::clientIp();
        if (!RateLimiter::allow('register', $ip, 10, 3600)) {
            return ['ok' => false, 'message' => '注册过于频繁，请稍后再试', 'redirect' => '/console/login.php'];
        }
        $username = trim($username);
        $mail = trim($mail);
        if ($username === '' || $password === '' || $mail === '') {
            return ['ok' => false, 'message' => '注册失败：请填写完整信息', 'redirect' => '/console/login.php'];
        }
        if (mb_strlen($username) > 64 || !Validator::email($mail)) {
            return ['ok' => false, 'message' => '注册失败：账号或邮箱格式不正确', 'redirect' => '/console/login.php'];
        }
        $repo = new UserRepository();
        if ($repo->findByUsername($username) !== null) {
            return ['ok' => false, 'message' => '注册失败：该账号已被注册', 'redirect' => '/console/login.php'];
        }
        $id = self::generateUserId($repo);
        $settings = Settings::get('setting_regist', []);
        $capacity = (float)($settings['capacity'] ?? 0.1);
        $rate = (float)($settings['rate'] ?? 0.5);
        $demoDate = '1970-01-01 00:00:00';
        try {
            $repo->create([
                'id' => $id,
                'username' => $username,
                'password' => Password::hash($password),
                'bdmail' => $mail,
                'capacity' => $capacity,
                'rate' => $rate,
                'rated' => 0,
                'capacityed' => 0,
                'vip' => $demoDate,
                'qddate' => $demoDate,
            ]);
        } catch (\Throwable $e) {
            Logger::error('register failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '注册失败，请稍后重试', 'redirect' => '/console/login.php'];
        }
        AuditService::record('register', 'user', $id, $id, 'success');
        return ['ok' => true, 'message' => '注册成功，请登录', 'redirect' => '/console/login.php'];
    }

    public static function generateUserId(UserRepository $repo, int $length = 7): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        do {
            $id = $letters[random_int(0, strlen($letters) - 1)];
            for ($i = 1; $i < $length; $i++) {
                $id .= $characters[random_int(0, strlen($characters) - 1)];
            }
        } while ($repo->idExists($id));
        return $id;
    }

    /**
     * 管理员账号密码登录。
     * @return array{ok:bool,message:string,redirect:string}
     */
    public static function adminLogin(string $username, string $password, ?string $ip = null): array
    {
        $ip = $ip ?? Security::clientIp();
        if (!RateLimiter::allow('admin_login', $ip, 10, 300)) {
            return ['ok' => false, 'message' => 'too many attempts', 'redirect' => '/admin/login.php?message=too+many+attempts'];
        }
        $repo = new UserRepository();
        $row = $repo->findAdminByUsername($username);
        if ($row === null) {
            AuditService::record('admin_login', 'admin', $username, null, 'failed');
            return ['ok' => false, 'message' => 'Username or password is incorrect.', 'redirect' => '/admin/login.php?message=' . rawurlencode('Username or password is incorrect.')];
        }
        $pdo = Database::pdo();
        if (Password::verifyAndUpgrade($pdo, 'users', 'username', $username, $password, (string)$row['password'])) {
            Session::loginAdmin();
            AuditService::record('admin_login', 'admin', $username, $username, 'success');
            return ['ok' => true, 'message' => 'ok', 'redirect' => '/admin/login.php?message=ok'];
        }
        AuditService::record('admin_login', 'admin', $username, null, 'failed');
        return ['ok' => false, 'message' => 'password is error.', 'redirect' => '/admin/login.php?message=' . rawurlencode('password is error.')];
    }

    public static function adminChangePassword(string $newPassword): bool
    {
        if (strlen($newPassword) < 6) {
            return false;
        }
        $repo = new UserRepository();
        $admin = $repo->firstAdminUsername();
        if ($admin === null) {
            return false;
        }
        $repo->updateAdminPassword($admin, Password::hash($newPassword));
        Session::logoutAdmin();
        AuditService::record('admin_change_password', 'admin', $admin, $admin, 'success');
        return true;
    }

    public static function userChangePassword(string $uid, string $oldPassword, string $newPassword): array
    {
        if (strlen($newPassword) < 6) {
            return ['ok' => false, 'message' => '新密码长度不能小于 6 位'];
        }
        $repo = new UserRepository();
        $row = $repo->findById($uid);
        if ($row === null || !Password::verify($oldPassword, (string)$row['password'])) {
            AuditService::record('change_password', 'user', $uid, $uid, 'old password mismatch');
            return ['ok' => false, 'message' => '旧密码错误'];
        }
        $repo->updatePassword($uid, Password::hash($newPassword));
        AuditService::record('change_password', 'user', $uid, $uid, 'success');
        return ['ok' => true, 'message' => '密码已更新，请重新登录'];
    }

    /**
     * 解析 API token（明文）→ 绑定 uid；未绑定/过期/不存在返回 null。
     */
    public static function apiUid(string $plainToken): ?string
    {
        $payload = self::tokenPayload($plainToken);
        if ($payload === null || empty($payload['user_id']) || !Validator::uid((string)$payload['user_id'])) {
            return null;
        }
        return (string)$payload['user_id'];
    }

    /**
     * 解析 API token（明文）→ 绑定 uid，失败抛出 401 JSON 终止。
     */
    public static function requireApiUid(string $plainToken): string
    {
        $uid = self::apiUid($plainToken);
        if ($uid === null) {
            throw new HttpException(401, 'error: unauthorized');
        }
        return $uid;
    }

    /** @return array<string,mixed>|null */
    public static function tokenPayload(string $plainToken): ?array
    {
        if ($plainToken === '') {
            return null;
        }
        try {
            $raw = RedisClient::connection()->get($plainToken);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $payload = json_decode($raw, true);
            if (!is_array($payload) || empty($payload['timestamp']) || (int)$payload['timestamp'] <= time()) {
                return null;
            }
            return $payload;
        } catch (\Throwable $e) {
            Logger::error('token lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    public static function tokenValid(string $plainToken): bool
    {
        $payload = self::tokenPayload($plainToken);
        return $payload !== null && isset($payload['user_id']) && $payload['user_id'] !== '';
    }

    public static function decryptCipherToken(string $cipher): string
    {
        return $cipher === '' ? '' : Crypto::decryptWithKeyRing($cipher);
    }

    /**
     * 生成绑定 uid 的 API token；uid 为空则生成未绑定 token（登录前动作）。
     */
    public static function issueToken(string $uid = ''): string
    {
        $redis = RedisClient::connection();
        $ttl = self::API_TOKEN_TTL;
        do {
            $token = bin2hex(random_bytes(16));
        } while ($redis->exists($token));
        $data = [
            'token' => $token,
            'timestamp' => time() + $ttl,
            'user_id' => $uid,
        ];
        $redis->setex($token, $ttl, (string)json_encode($data));
        return $token;
    }

    /**
     * 获取/刷新当前会话 token，并返回其加密形式（与旧前端契约一致）。
     */
    public static function sessionEncryptedToken(?string $uid = null): string
    {
        Session::start();
        $plain = isset($_SESSION['token']) ? (string)$_SESSION['token'] : '';
        if ($plain === '' || !self::tokenValid($plain)) {
            if ($uid === null) {
                $uid = isset($_SESSION['user_id']) ? (string)$_SESSION['user_id'] : '';
            }
            $plain = self::issueToken($uid);
            $_SESSION['token'] = $plain;
        } elseif ($uid !== null && $uid !== '') {
            // 确保 token 绑定 uid（旧会话 token 未绑定场景）
            $payload = self::tokenPayload($plain);
            if ($payload !== null && empty($payload['user_id'])) {
                $payload['user_id'] = $uid;
                RedisClient::connection()->setex($plain, max(1, (int)$payload['timestamp'] - time()), (string)json_encode($payload));
            }
        }
        return Crypto::encrypt($plain, 'E', (string)\App\Support\Config::get('app_key', ''));
    }
}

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
                Session::loginConsole((string)$row['id'], (string)$row['username'], (int)($row['session_epoch'] ?? 0));
                AuditService::record('login', 'user', (string)$row['id'], (string)$row['id'], 'success');
                $redirect = '/console/' . Crypto::encodeId((string)$row['id']);
                return ['ok' => true, 'message' => '登录成功', 'redirect' => $redirect, 'uid' => (string)$row['id'], 'username' => (string)$row['username']];
            }
        }
        AuditService::record('login', 'user', $account, null, 'failed');
        return ['ok' => false, 'message' => '密码错误，登录失败', 'redirect' => '/console/login.php', 'uid' => '', 'username' => ''];
    }

    /**
     * 用户注册（P3 F-01：必须通过服务端邮箱验证码校验）。
     * @return array{ok:bool,message:string,redirect:string}
     */
    public static function register(string $username, string $password, string $mail, ?string $ip = null, string $emailCode = ''): array
    {
        $ip = $ip ?? Security::clientIp();
        if (!RateLimiter::allow('register', $ip, 10, 3600)) {
            return ['ok' => false, 'message' => '注册过于频繁，请稍后再试', 'redirect' => '/console/login.php'];
        }
        $username = trim($username);
        $mail = strtolower(trim($mail));
        if ($username === '' || $password === '' || $mail === '') {
            return ['ok' => false, 'message' => '注册失败：请填写完整信息', 'redirect' => '/console/login.php'];
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{4,32}$/', $username)) {
            return ['ok' => false, 'message' => '注册失败：账号需为 4-32 位字母、数字、下划线或连字符', 'redirect' => '/console/login.php'];
        }
        if (strlen($password) < 6 || strlen($password) > 72) {
            return ['ok' => false, 'message' => '注册失败：密码长度需为 6-72 位', 'redirect' => '/console/login.php'];
        }
        if (!Validator::email($mail)) {
            return ['ok' => false, 'message' => '注册失败：邮箱格式不正确', 'redirect' => '/console/login.php'];
        }
        $repo = new UserRepository();
        if ($repo->findByUsername($username) !== null) {
            return ['ok' => false, 'message' => '注册失败：该账号已被注册', 'redirect' => '/console/login.php'];
        }
        if ($repo->findByEmail($mail) !== null) {
            return ['ok' => false, 'message' => '注册失败：该邮箱已被注册', 'redirect' => '/console/login.php'];
        }
        $codeCheck = EmailCodeService::verify('register', $mail, $emailCode, $ip);
        if (!$codeCheck['ok']) {
            return ['ok' => false, 'message' => '注册失败：' . $codeCheck['message'], 'redirect' => '/console/login.php'];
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
            $repo->markMailVerified($id);
        } catch (\Throwable $e) {
            Logger::error('register failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '注册失败，请稍后重试', 'redirect' => '/console/login.php'];
        }
        AuditService::record('register', 'user', $id, $id, 'success mail_verified=1');
        return ['ok' => true, 'message' => '注册成功，请登录', 'redirect' => '/console/login.php'];
    }

    /**
     * 邮箱验证码找回密码（P3 F-01）：重置后旧会话与所有 API token 立即失效。
     * @return array{ok:bool,message:string}
     */
    public static function resetPasswordByEmail(string $mail, string $emailCode, string $newPassword, ?string $ip = null): array
    {
        $ip = $ip ?? Security::clientIp();
        if (!RateLimiter::allow('password_reset', $ip, 10, 3600)) {
            return ['ok' => false, 'message' => '操作过于频繁，请稍后再试'];
        }
        $mail = strtolower(trim($mail));
        if (!Validator::email($mail)) {
            return ['ok' => false, 'message' => '请输入有效的邮箱地址'];
        }
        if (strlen($newPassword) < 6 || strlen($newPassword) > 72) {
            return ['ok' => false, 'message' => '新密码长度需为 6-72 位'];
        }
        $codeCheck = EmailCodeService::verify('reset', $mail, $emailCode, $ip);
        if (!$codeCheck['ok']) {
            AuditService::record('password_reset', 'user', $mail, null, 'code verify failed');
            return ['ok' => false, 'message' => $codeCheck['message']];
        }
        $repo = new UserRepository();
        $row = $repo->findByEmail($mail);
        if ($row === null) {
            return ['ok' => false, 'message' => '验证码不正确或已过期'];
        }
        $uid = (string)$row['id'];
        try {
            Database::transaction(function () use ($repo, $uid, $newPassword) {
                $repo->updatePasswordAndBumpEpoch($uid, Password::hash($newPassword));
            });
        } catch (\Throwable $e) {
            Logger::error('reset password failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '密码重置失败，请稍后重试'];
        }
        self::revokeUserTokens($uid);
        AuditService::record('password_reset', 'user', $uid, $uid, 'success');
        return ['ok' => true, 'message' => '密码已重置，请使用新密码登录'];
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
        if (strlen($newPassword) < 6 || strlen($newPassword) > 72) {
            return ['ok' => false, 'message' => '新密码长度需为 6-72 位'];
        }
        if (hash_equals($oldPassword, $newPassword)) {
            return ['ok' => false, 'message' => '新密码不能与旧密码相同'];
        }
        $repo = new UserRepository();
        $row = $repo->findById($uid);
        if ($row === null || !Password::verify($oldPassword, (string)$row['password'])) {
            AuditService::record('change_password', 'user', $uid, $uid, 'old password mismatch');
            return ['ok' => false, 'message' => '旧密码错误'];
        }
        try {
            Database::transaction(function () use ($repo, $uid, $newPassword) {
                $repo->updatePasswordAndBumpEpoch($uid, Password::hash($newPassword));
            });
        } catch (\Throwable $e) {
            Logger::error('change password failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '密码更新失败，请稍后重试'];
        }
        $revoked = self::revokeUserTokens($uid);
        AuditService::record('change_password', 'user', $uid, $uid, 'success revoked_tokens=' . $revoked);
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
        $uid = (string)$payload['user_id'];
        // F-02：新签发 token 带 session_epoch；若用户已改密/重置则旧 token 立即失效
        if (array_key_exists('epoch', $payload) && $payload['epoch'] !== null) {
            try {
                $current = (new UserRepository())->sessionEpoch($uid);
                if ($current !== null && (int)$payload['epoch'] !== $current) {
                    return null;
                }
            } catch (\Throwable $e) {
                return null;
            }
        }
        return $uid;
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
        if ($uid !== '') {
            try {
                $epoch = (new UserRepository())->sessionEpoch($uid);
                if ($epoch !== null) {
                    $data['epoch'] = $epoch;
                }
            } catch (\Throwable $e) {
                // 无数据库上下文的调用（单元测试）保持兼容，不阻断签发
            }
        }
        $redis->setex($token, $ttl, (string)json_encode($data));
        if ($uid !== '') {
            self::registerUserToken($uid, $token, $ttl);
        }
        return $token;
    }

    private static function tokenSetKey(string $uid): string
    {
        return 'csd:user:tokens:' . $uid;
    }

    private static function registerUserToken(string $uid, string $token, int $ttl): void
    {
        try {
            $redis = RedisClient::connection();
            $key = self::tokenSetKey($uid);
            $redis->sAdd($key, $token);
            $redis->expire($key, max(3600, $ttl * 2));
        } catch (\Throwable $e) {
            Logger::warning('token set track failed: ' . $e->getMessage());
        }
    }

    /** 撤销用户全部 API token（改密/重置密码时调用）。 */
    public static function revokeUserTokens(string $uid): int
    {
        if ($uid === '') {
            return 0;
        }
        try {
            $redis = RedisClient::connection();
            $key = self::tokenSetKey($uid);
            $members = $redis->sMembers($key);
            $count = 0;
            foreach ((array)$members as $token) {
                if (is_string($token) && $token !== '') {
                    $redis->del($token);
                    $count++;
                }
            }
            $redis->del($key);
            return $count;
        } catch (\Throwable $e) {
            Logger::error('revoke user tokens failed: ' . $e->getMessage());
            return 0;
        }
    }

    public static function revokeToken(string $plainToken): void
    {
        if ($plainToken === '') {
            return;
        }
        try {
            $payload = self::tokenPayload($plainToken);
            $redis = RedisClient::connection();
            $redis->del($plainToken);
            if (is_array($payload) && !empty($payload['user_id'])) {
                $redis->sRem(self::tokenSetKey((string)$payload['user_id']), $plainToken);
            }
        } catch (\Throwable $e) {
            // ignore
        }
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

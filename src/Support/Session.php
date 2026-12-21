<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 统一会话与身份上下文（P2 A-02/A-06，整合 P0 S-03/S-14）
 */
final class Session
{
    public const CONSOLE_LIFETIME = 7200;
    public const ADMIN_LIFETIME = 7200;

    public static function start(?int $lifetime = null): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if ($lifetime !== null) {
            ini_set('session.gc_maxlifetime', (string)$lifetime);
        }
        session_set_cookie_params([
            'lifetime' => $lifetime ?? 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        ]);
        session_start();
    }

    public static function consoleUid(): ?string
    {
        self::start();
        $authorized = isset($_SESSION['authorized']) && $_SESSION['authorized'] === true;
        $notExpired = isset($_SESSION['expires_at']) && is_numeric($_SESSION['expires_at'])
            && time() < (int)$_SESSION['expires_at'];
        $uid = isset($_SESSION['user_id']) ? (string)$_SESSION['user_id'] : '';
        if (!$authorized || !$notExpired || $uid === '' || !Validator::uid($uid)) {
            return null;
        }
        // F-02：改密/重置密码会递增 session_epoch，旧会话 Cookie 立即失效（全端退出）
        try {
            $row = (new \App\Repositories\UserRepository())->findById($uid);
            if ($row === null) {
                return null;
            }
            $currentEpoch = (int)($row['session_epoch'] ?? 0);
            $sessionEpoch = isset($_SESSION['session_epoch']) ? (int)$_SESSION['session_epoch'] : 0;
            if ($sessionEpoch !== $currentEpoch) {
                return null;
            }
        } catch (\Throwable $e) {
            // 数据库不可用时保持鉴权失败（默认拒绝），避免绕过会话纪元校验
            return null;
        }
        return $uid;
    }

    public static function requireConsole(): string
    {
        $uid = self::consoleUid();
        if ($uid === null) {
            throw new \App\Http\HttpException(302, '', ['Location' => '/console/login.php']);
        }
        return $uid;
    }

    public static function adminLogged(): bool
    {
        self::start();
        return !empty($_SESSION['auth_admin_login']);
    }

    public static function requireAdmin(): void
    {
        if (!self::adminLogged()) {
            throw new \App\Http\HttpException(302, '', ['Location' => '/admin/login.php']);
        }
    }

    public static function loginConsole(string $uid, string $username, int $epoch = 0): void
    {
        self::start(self::CONSOLE_LIFETIME);
        session_regenerate_id(true);
        setcookie('user_key_' . $uid, $uid, [
            'expires' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        ]);
        setcookie('user_key', $uid, [
            'expires' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        ]);
        setcookie('user_key2', $username, [
            'expires' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        ]);
        $_SESSION['authorized'] = true;
        $_SESSION['expires_at'] = time() + self::CONSOLE_LIFETIME;
        $_SESSION['user_id'] = $uid;
        $_SESSION['session_epoch'] = $epoch;
    }

    public static function loginAdmin(): void
    {
        self::start(self::ADMIN_LIFETIME);
        session_regenerate_id(true);
        $_SESSION['auth_admin_login'] = true;
    }

    public static function logoutConsole(): void
    {
        self::start();
        session_destroy();
        foreach ($_COOKIE as $key => $value) {
            setcookie((string)$key, '', ['expires' => 1, 'path' => '/']);
        }
    }

    public static function logoutAdmin(): void
    {
        self::start();
        session_regenerate_id(true);
        session_destroy();
    }

    public static function writeClose(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}

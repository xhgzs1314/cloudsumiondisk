<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\DirectoryRepository;
use App\Repositories\ShareRepository;
use App\Support\Crypto;
use App\Support\Logger;
use App\Support\RateLimiter;
use App\Support\Security;
use App\Support\Session;
use App\Support\Validator;

/**
 * 分享空间服务（P2 A-06）
 * - 分享空间配置（head/title/password/bkg/notice）读写与校验
 * - 分享落地页数据与密码校验
 * - shares 表基础 CRUD（P3 F-03 的底层能力）
 */
final class ShareService
{
    public static function configDir(): string
    {
        return CSD_STORAGE_PATH . '/uploads';
    }

    public static function configPath(string $uid): string
    {
        return self::configDir() . '/' . $uid . '/drivenormalpz.afikconfig';
    }

    public static function defaultConfig(): array
    {
        return [
            'head' => '云岚档案局',
            'title' => '卷宗清单',
            'password' => 'null',
            'bkg1' => 'null',
            'bkg2' => 'null',
            'notice' => '[]',
        ];
    }

    /** @return array{raw:array<string,string>,notice:array<int,array{0:string,1:string}>,notice_text:string} */
    public static function readConfig(string $uid): array
    {
        $defaults = self::defaultConfig();
        $path = self::configPath($uid);
        $raw = $defaults;
        if (is_file($path)) {
            $text = (string)file_get_contents($path);
            foreach (explode("\n", $text) as $line) {
                $line = trim($line);
                if ($line === '' || substr($line, -1) !== ';') {
                    continue;
                }
                $line = substr($line, 0, -1);
                if (preg_match('/^(\w+)\->(.+)$/', $line, $m)) {
                    $raw[$m[1]] = $m[2];
                }
            }
        }
        $notice = [];
        if (!empty($raw['notice']) && $raw['notice'] !== 'null') {
            $decoded = json_decode($raw['notice'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_array($item)) {
                        $notice[] = [(string)($item[0] ?? ''), (string)($item[1] ?? '')];
                    }
                }
            }
        }
        $noticeText = '';
        foreach ($notice as $item) {
            $noticeText .= $item[0] . '||' . $item[1] . "\n";
        }
        return ['raw' => $raw, 'notice' => $notice, 'notice_text' => rtrim($noticeText)];
    }

    public static function saveConfig(string $uid, array $values): bool
    {
        $dir = self::configDir() . '/' . $uid;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $content = '';
        foreach ($values as $key => $value) {
            $content .= $key . '->' . $value . ";\n";
        }
        return file_put_contents(self::configPath($uid), rtrim($content, "\n"), LOCK_EX) !== false;
    }

    /**
     * 控制台保存分享空间设置（前端传 alists JSON 字符串或数组，6 项）。
     * @return array{success:bool,message:string}
     */
    public static function saveFromConsole(string $uid, mixed $alists): array
    {
        if (is_string($alists)) {
            $decoded = json_decode($alists, true);
        } else {
            $decoded = $alists;
        }
        if (!is_array($decoded) || count($decoded) < 6) {
            return ['success' => false, 'message' => 'error: invalid share settings'];
        }
        $head = trim((string)($decoded[0] ?? ''));
        $title = trim((string)($decoded[1] ?? ''));
        $password = trim((string)($decoded[2] ?? ''));
        $bkg1 = trim((string)($decoded[3] ?? ''));
        $bkg2 = trim((string)($decoded[4] ?? ''));
        $noticeLines = (string)($decoded[5] ?? '');

        if ($head === '') {
            $head = 'CloudsumionDisk';
        }
        if ($title === '') {
            $title = '文件分享';
        }
        if ($password === '' || strtolower($password) === 'null') {
            $password = 'null';
        }
        if ($bkg1 === '' || strtolower($bkg1) === 'null') {
            $bkg1 = 'null';
        }
        if ($bkg2 === '' || strtolower($bkg2) === 'null') {
            $bkg2 = 'null';
        }
        foreach ([$head, $title, $password, $bkg1, $bkg2] as $value) {
            if (mb_strlen($value) > 200 || preg_match('/[\r\n]/', $value)) {
                return ['success' => false, 'message' => 'error: invalid characters in settings'];
            }
        }
        if (!Validator::safeRelativeAsset($bkg1) || !Validator::safeRelativeAsset($bkg2)) {
            return ['success' => false, 'message' => 'error: invalid background url'];
        }
        $notice = [];
        foreach (explode("\n", $noticeLines) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = explode('||', $line, 2);
            $notice[] = [trim((string)($parts[0] ?? '')), trim((string)($parts[1] ?? ''))];
        }
        $values = [
            'head' => $head,
            'title' => $title,
            'password' => $password,
            'bkg1' => $bkg1,
            'bkg2' => $bkg2,
            'notice' => (string)json_encode($notice, JSON_UNESCAPED_UNICODE),
        ];
        $ok = self::saveConfig($uid, $values);
        if ($ok) {
            AuditService::record('share_config_save', 'user', $uid, $uid, 'password=' . ($password === 'null' ? 'no' : 'yes'));
        }
        return ['success' => $ok, 'message' => $ok ? 'success' : 'error: file write failed'];
    }

    public static function spaceUrl(string $uid): string
    {
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $protocol . '://' . $host . '/share/' . Crypto::encodeId($uid);
    }

    /**
     * 分享落地页数据。
     * @return array<string,mixed>|null
     */
    public static function sharePageData(string $encToken, string $pathId = '/'): ?array
    {
        $uid = Crypto::decryptWithKeyRing($encToken);
        if ($uid === '' || $uid === 'null' || !Validator::uid($uid)) {
            return null;
        }
        $config = self::readConfig($uid);
        $raw = $config['raw'];
        $pathId = $pathId === '' ? '/' : $pathId;
        if ($pathId !== '/' && (new DirectoryRepository())->findOwned($uid, $pathId) === null) {
            $pathId = '/';
        }
        $dirRepo = new DirectoryRepository();
        $folders = $dirRepo->listChildren($uid, $pathId);
        $files = (new \App\Repositories\FileRepository())->listByOwnerAndDir($uid, $pathId);
        return [
            'uid' => $uid,
            'head' => ($raw['head'] === '' || $raw['head'] === 'null') ? '云岚档案局' : $raw['head'],
            'title' => ($raw['title'] === '' || $raw['title'] === 'null') ? '卷宗清单' : $raw['title'],
            'password' => ($raw['password'] ?? 'null') === '' ? 'null' : ($raw['password'] ?? 'null'),
            'bkg1' => (!empty($raw['bkg1']) && $raw['bkg1'] !== 'null') ? $raw['bkg1'] : '/ast/photo/background1.jpeg',
            'bkg2' => (!empty($raw['bkg2']) && $raw['bkg2'] !== 'null') ? $raw['bkg2'] : '/ast/photo/background1.jpeg',
            'notice' => $config['notice'],
            'folders' => $folders,
            'files' => $files,
            'pathid' => $pathId,
            'enc_token' => $encToken,
        ];
    }

    public static function requiresPassword(array $pageData): bool
    {
        return strtolower((string)$pageData['password']) !== 'null' && (string)$pageData['password'] !== '';
    }

    private static function sessionKey(string $encToken): string
    {
        return 'share_auth_' . sha1($encToken);
    }

    public static function isUnlocked(string $encToken, array $pageData): bool
    {
        if (!self::requiresPassword($pageData)) {
            return true;
        }
        Session::start();
        $key = self::sessionKey($encToken);
        $expiresKey = $key . '_until';
        if (empty($_SESSION[$key]) || !hash_equals((string)$pageData['password'], (string)$_SESSION[$key])) {
            return false;
        }
        return !empty($_SESSION[$expiresKey]) && time() <= (int)$_SESSION[$expiresKey];
    }

    /**
     * @return array{ok:bool,error:string}
     */
    public static function verifyPassword(string $encToken, string $input, array $pageData): array
    {
        $identity = Security::clientIp() . '|' . $encToken;
        if (!RateLimiter::allow('share_password', $identity, 10, 300)) {
            return ['ok' => false, 'error' => '尝试次数过多，请稍后再试。'];
        }
        $input = trim($input);
        if ($input === '' || !hash_equals((string)$pageData['password'], $input)) {
            AuditService::record('share_password_failed', 'share', substr($encToken, 0, 16), null, 'ip=' . Security::clientIp());
            return ['ok' => false, 'error' => '交付凭证不正确，请重新输入。'];
        }
        Session::start();
        $key = self::sessionKey($encToken);
        $_SESSION[$key] = $input;
        $_SESSION[$key . '_until'] = time() + 3600;
        Session::writeClose();
        return ['ok' => true, 'error' => ''];
    }

    public static function createShareLink(string $userId, string $resourceType, string $resourceId, ?string $password, ?string $expiresAt, string $permission = 'view'): array
    {
        $token = bin2hex(random_bytes(16));
        $passwordHash = ($password === null || $password === '') ? null : \App\Support\Password::hash($password);
        $repo = new ShareRepository();
        $id = $repo->create([
            'user_id' => $userId,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'token' => $token,
            'password_hash' => $passwordHash,
            'expires_at' => $expiresAt,
            'permission' => $permission,
        ]);
        AuditService::record('share_link_create', 'share', (string)$id, $userId, $resourceType . ':' . $resourceId);
        return ['id' => $id, 'token' => $token];
    }
}

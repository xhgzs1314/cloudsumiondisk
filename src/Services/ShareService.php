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
        $files = (new \App\Repositories\FileRepository())->listPublicByOwnerAndDir($uid, $pathId);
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

    /**
     * 创建文件/目录分享链接（P3 F-03）。
     *
     * @param array{expires_in?:int|string,expires_at?:string,password?:string,permission?:string} $options
     * @return array{ok:bool,message:string,id?:int,token?:string,url?:string}
     */
    public static function createLink(string $userId, string $resourceType, string $resourceId, array $options = []): array
    {
        $resourceType = strtolower(trim($resourceType));
        $resourceId = trim($resourceId);
        if (!in_array($resourceType, ['file', 'dir'], true)) {
            return ['ok' => false, 'message' => '不支持的分享对象类型'];
        }
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $resourceId)) {
            return ['ok' => false, 'message' => '分享对象不存在'];
        }
        if ($resourceType === 'file') {
            $file = (new \App\Repositories\FileRepository())->findOwned($userId, $resourceId);
            if ($file === null) {
                return ['ok' => false, 'message' => '文件不存在或无权分享'];
            }
        } else {
            $dir = (new DirectoryRepository())->findOwned($userId, $resourceId);
            if ($dir === null) {
                return ['ok' => false, 'message' => '目录不存在或无权分享'];
            }
        }

        $permission = strtolower(trim((string)($options['permission'] ?? 'download')));
        if (!in_array($permission, ['view', 'download'], true)) {
            $permission = 'download';
        }

        $expiresAt = null;
        if (!empty($options['expires_at']) && is_string($options['expires_at'])) {
            $raw = trim($options['expires_at']);
            $ts = strtotime($raw);
            if ($ts === false) {
                return ['ok' => false, 'message' => '有效期格式不正确'];
            }
            if ($ts <= time() || $ts > time() + 366 * 86400) {
                return ['ok' => false, 'message' => '有效期需在未来 366 天内'];
            }
            $expiresAt = date('Y-m-d H:i:s', $ts);
        } else {
            $days = $options['expires_in'] ?? 7;
            if (!is_numeric($days)) {
                return ['ok' => false, 'message' => '有效期格式不正确'];
            }
            $days = (int)$days;
            if ($days < 0 || $days > 366) {
                return ['ok' => false, 'message' => '有效期需为 0（永久）或 1-366 天'];
            }
            if ($days > 0) {
                $expiresAt = date('Y-m-d H:i:s', time() + $days * 86400);
            }
        }

        $password = trim((string)($options['password'] ?? ''));
        $passwordHash = null;
        if ($password !== '') {
            if (strlen($password) < 4 || strlen($password) > 64) {
                return ['ok' => false, 'message' => '访问密码长度需为 4-64 位'];
            }
            $passwordHash = \App\Support\Password::hash($password);
        }

        $token = bin2hex(random_bytes(16));
        $repo = new ShareRepository();
        try {
            $id = $repo->create([
                'user_id' => $userId,
                'resource_type' => $resourceType,
                'resource_id' => $resourceId,
                'token' => $token,
                'password_hash' => $passwordHash,
                'expires_at' => $expiresAt,
                'permission' => $permission,
            ]);
        } catch (\Throwable $e) {
            Logger::error('share link create failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '分享链接创建失败，请稍后重试'];
        }
        AuditService::record(
            'share_link_create',
            'share',
            (string)$id,
            $userId,
            $resourceType . ':' . $resourceId . ' perm=' . $permission . ' expires=' . ($expiresAt ?? 'never') . ' pwd=' . ($passwordHash !== null ? 'yes' : 'no')
        );
        return ['ok' => true, 'message' => '分享链接已创建', 'id' => $id, 'token' => $token, 'url' => self::linkUrl($token)];
    }

    public static function createShareLink(string $userId, string $resourceType, string $resourceId, ?string $password, ?string $expiresAt, string $permission = 'download'): array
    {
        $options = ['password' => (string)($password ?? ''), 'permission' => $permission, 'expires_in' => 0];
        if ($expiresAt !== null && $expiresAt !== '') {
            $options['expires_at'] = $expiresAt;
        }
        return self::createLink($userId, $resourceType, $resourceId, $options);
    }

    public static function linkUrl(string $token): string
    {
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $protocol . '://' . $host . '/shared/' . $token;
    }

    public static function linkStatus(array $row): string
    {
        if (!empty($row['revoked_at'])) {
            return 'revoked';
        }
        if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) <= time()) {
            return 'expired';
        }
        return 'active';
    }

    /**
     * 控制台分享链接列表（含状态与对象名）。
     * @return array<int,array<string,mixed>>
     */
    public static function listLinks(string $userId): array
    {
        $rows = (new ShareRepository())->listByUser($userId);
        $fileRepo = new \App\Repositories\FileRepository();
        $dirRepo = new DirectoryRepository();
        foreach ($rows as &$row) {
            $status = self::linkStatus($row);
            $name = '（对象已删除）';
            $active = false;
            if ($row['resource_type'] === 'file') {
                $file = $fileRepo->findOwned($userId, (string)$row['resource_id']);
                if ($file !== null) {
                    $name = (string)$file['names'];
                    $active = true;
                }
            } else {
                $dir = $dirRepo->findOwned($userId, (string)$row['resource_id']);
                if ($dir !== null) {
                    $name = (string)$dir['names'];
                    $active = true;
                }
            }
            if ($status === 'active' && !$active) {
                $status = 'invalid';
            }
            $row['status'] = $status;
            $row['resource_name'] = $name;
            $row['url'] = self::linkUrl((string)$row['token']);
            $row['requires_password'] = !empty($row['password_hash']);
        }
        unset($row);
        return $rows;
    }

    /**
     * 解析分享链接状态与资源。
     * @return array{state:string,row?:array<string,mixed>,file?:array<string,mixed>,dir?:array<string,mixed>,name?:string}
     */
    public static function resolveLink(string $token): array
    {
        if ($token === '' || !preg_match('/^[a-f0-9]{16,64}$/', $token)) {
            return ['state' => 'missing'];
        }
        $repo = new ShareRepository();
        $row = $repo->findByToken($token);
        if ($row === null) {
            return ['state' => 'missing'];
        }
        $status = self::linkStatus($row);
        if ($status !== 'active') {
            return ['state' => $status, 'row' => $row];
        }
        $owner = (string)$row['user_id'];
        if ($row['resource_type'] === 'file') {
            $file = (new \App\Repositories\FileRepository())->findOwned($owner, (string)$row['resource_id']);
            if ($file === null) {
                return ['state' => 'invalid', 'row' => $row];
            }
            return ['state' => 'active', 'row' => $row, 'file' => $file, 'name' => (string)$file['names']];
        }
        $dir = (new DirectoryRepository())->findOwned($owner, (string)$row['resource_id']);
        if ($dir === null) {
            return ['state' => 'invalid', 'row' => $row];
        }
        return ['state' => 'active', 'row' => $row, 'dir' => $dir, 'name' => (string)$dir['names']];
    }

    public static function linkRequiresPassword(array $row): bool
    {
        return !empty($row['password_hash']);
    }

    private static function linkSessionKey(string $token): string
    {
        return 'share_link_auth_' . sha1($token);
    }

    public static function isLinkUnlocked(string $token, array $row): bool
    {
        if (!self::linkRequiresPassword($row)) {
            return true;
        }
        Session::start();
        $key = self::linkSessionKey($token);
        $until = (int)($_SESSION[$key . '_until'] ?? 0);
        return !empty($_SESSION[$key]) && $until >= time();
    }

    /** @return array{ok:bool,error:string} */
    public static function verifyLinkPassword(string $token, string $input, array $row): array
    {
        if (!self::linkRequiresPassword($row)) {
            return ['ok' => true, 'error' => ''];
        }
        $identity = Security::clientIp() . '|' . $token;
        if (!RateLimiter::allow('share_link_password', $identity, 10, 300)) {
            return ['ok' => false, 'error' => '尝试次数过多，请稍后再试。'];
        }
        $input = trim($input);
        if ($input === '' || !\App\Support\Password::verify($input, (string)$row['password_hash'])) {
            AuditService::record('share_link_password_failed', 'share', (string)$row['id'], null, 'ip=' . Security::clientIp());
            return ['ok' => false, 'error' => '访问密码不正确，请重新输入。'];
        }
        Session::start();
        $key = self::linkSessionKey($token);
        $_SESSION[$key] = true;
        $_SESSION[$key . '_until'] = time() + 3600;
        Session::writeClose();
        return ['ok' => true, 'error' => ''];
    }

    public static function recordLinkAccess(array $row): void
    {
        try {
            (new ShareRepository())->incrementAccess((int)$row['id']);
        } catch (\Throwable $e) {
            Logger::warning('share link access count failed: ' . $e->getMessage());
        }
    }

    public static function revokeLink(string $userId, int $id): array
    {
        if ($id <= 0) {
            return ['ok' => false, 'message' => '无效的分享编号'];
        }
        $ok = (new ShareRepository())->revoke($userId, $id);
        if ($ok) {
            AuditService::record('share_link_revoke', 'share', (string)$id, $userId, 'revoked');
            return ['ok' => true, 'message' => '分享链接已撤销'];
        }
        return ['ok' => false, 'message' => '分享链接不存在或已撤销'];
    }

    /**
     * 判断文件是否属于该链接可访问范围（链接文件本身，或目录链接下的后代文件）。
     */
    public static function linkAllowsFile(array $row, array $file): bool
    {
        $owner = (string)$row['user_id'];
        if ((string)($file['froms'] ?? '') !== $owner || empty($file['id'])) {
            return false;
        }
        if ($row['resource_type'] === 'file') {
            return (string)$file['id'] === (string)$row['resource_id'];
        }
        $rootId = (string)$row['resource_id'];
        $fileDir = (string)($file['isdic'] ?? '/');
        if ($fileDir === $rootId) {
            return true;
        }
        $dirRepo = new DirectoryRepository();
        if ($dirRepo->findOwned($owner, $rootId) === null) {
            return false;
        }
        $pdo = \App\Support\Database::pdo();
        return $dirRepo->isDescendantOf($pdo, $owner, $fileDir, $rootId);
    }

    /**
     * 目录分享链接的清单（限制在分享目录子树内）。
     * @return array{folders:array<int,array<string,mixed>>,files:array<int,array<string,mixed>>,current:string,root:string}
     */
    public static function linkListing(array $row, string $requestedDir = ''): array
    {
        $owner = (string)$row['user_id'];
        $root = (string)$row['resource_id'];
        $dirRepo = new DirectoryRepository();
        $current = $root;
        if ($requestedDir !== '' && $requestedDir !== $root && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $requestedDir)) {
            $isDescendant = $dirRepo->findOwned($owner, $requestedDir) !== null
                && $dirRepo->isDescendantOf(\App\Support\Database::pdo(), $owner, $requestedDir, $root);
            if ($isDescendant) {
                $current = $requestedDir;
            }
        }
        return [
            'folders' => $dirRepo->listChildren($owner, $current),
            'files' => (new \App\Repositories\FileRepository())->listPublicByOwnerAndDir($owner, $current),
            'current' => $current,
            'root' => $root,
        ];
    }
}

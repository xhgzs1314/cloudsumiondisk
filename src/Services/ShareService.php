<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\ShareRepository;
use App\Repositories\ShareSpaceRepository;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Logger;
use App\Support\Password;
use App\Support\RateLimiter;
use App\Support\Security;
use App\Support\Session;
use App\Support\Validator;

/**
 * 分享空间与分享链接服务
 * - 分享空间配置存 share_spaces（数据库），支持主题、布局、排序、展示开关等个性化项
 * - 分享链接支持多文件/多卷宗（share_link_items），并支持开放对象、权限、有效期、访问密码调整
 */
final class ShareService
{
    public const ACCENTS = ['gold', 'ink', 'jade', 'crimson'];
    public const LAYOUTS = ['list', 'card'];
    public const SORTS = ['time', 'name', 'size'];
    public const AUDIENCES = ['public', 'login'];
    public const MAX_SHARE_ITEMS = 100;

    public static function defaultConfig(): array
    {
        return [
            'head' => '云岚档案局',
            'title' => '卷宗清单',
            'password' => 'null',
            'password_hint' => '',
            'bkg1' => 'null',
            'bkg2' => 'null',
            'notice' => '[]',
            'tagline' => '',
            'footer' => '',
            'accent' => 'gold',
            'layout' => 'list',
            'sort_by' => 'time',
            'show_meta' => '1',
            'show_notice' => '1',
            'allow_preview' => '1',
        ];
    }

    /**
     * @return array{raw:array<string,string>,notice:array<int,array{0:string,1:string}>,notice_text:string}
     */
    public static function readConfig(string $uid): array
    {
        $defaults = self::defaultConfig();
        $raw = $defaults;
        $row = (new ShareSpaceRepository())->find($uid);
        if ($row !== null) {
            foreach ($defaults as $key => $default) {
                if (array_key_exists($key, $row)) {
                    $value = $row[$key];
                    $raw[$key] = is_int($value) || is_float($value) ? (string)$value : (string)($value ?? '');
                }
            }
        }
        // 兜底规范化，避免历史坏值影响展示
        if (trim($raw['head']) === '' || strtolower($raw['head']) === 'null') {
            $raw['head'] = (string)$defaults['head'];
        }
        if (trim($raw['title']) === '' || strtolower($raw['title']) === 'null') {
            $raw['title'] = (string)$defaults['title'];
        }
        if ($raw['password'] === '' || strtolower($raw['password']) === 'null') {
            $raw['password'] = 'null';
        }
        foreach (['bkg1', 'bkg2'] as $key) {
            if (trim($raw[$key]) === '' || strtolower($raw[$key]) === 'null') {
                $raw[$key] = 'null';
            }
        }
        if (!in_array($raw['accent'], self::ACCENTS, true)) {
            $raw['accent'] = 'gold';
        }
        if (!in_array($raw['layout'], self::LAYOUTS, true)) {
            $raw['layout'] = 'list';
        }
        if (!in_array($raw['sort_by'], self::SORTS, true)) {
            $raw['sort_by'] = 'time';
        }
        foreach (['show_meta', 'show_notice', 'allow_preview'] as $key) {
            $raw[$key] = (string)$raw[$key] === '0' ? '0' : '1';
        }

        $notice = [];
        $noticeRaw = trim($raw['notice']);
        if ($noticeRaw !== '' && $noticeRaw !== 'null') {
            $decoded = json_decode($noticeRaw, true);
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

    /**
     * 控制台保存分享空间设置：兼容旧 alists 数组/JSON（前 6 项）与命名对象（全部个性化项）。
     * @param mixed $alists
     * @param array<string,mixed> $extra
     * @return array{success:bool,message:string}
     */
    public static function saveFromConsole(string $uid, mixed $alists, array $extra = []): array
    {
        if (is_string($alists)) {
            $decoded = json_decode($alists, true);
        } else {
            $decoded = $alists;
        }
        if (!is_array($decoded)) {
            return ['success' => false, 'message' => '配置格式不正确'];
        }
        $known = array_keys(self::defaultConfig());
        $provided = [];
        $isNamed = false;
        foreach ($known as $knownKey) {
            if (array_key_exists($knownKey, $decoded)) {
                $isNamed = true;
                break;
            }
        }
        if ($isNamed) {
            foreach ($known as $key) {
                if (array_key_exists($key, $decoded)) {
                    $provided[$key] = $decoded[$key];
                }
            }
        } else {
            if (count($decoded) < 6) {
                return ['success' => false, 'message' => '配置内容不完整'];
            }
            $legacyMap = [0 => 'head', 1 => 'title', 2 => 'password', 3 => 'bkg1', 4 => 'bkg2', 5 => 'notice'];
            foreach ($legacyMap as $index => $key) {
                $provided[$key] = $decoded[$index] ?? '';
            }
            $extraNamed = isset($extra['settings']) && is_array($extra['settings']) ? $extra['settings'] : $extra;
            foreach ($known as $key) {
                if (array_key_exists($key, $extraNamed)) {
                    $provided[$key] = $extraNamed[$key];
                }
            }
        }

        $current = self::readConfig($uid)['raw'];
        $merged = $current;
        foreach ($provided as $key => $value) {
            $merged[$key] = is_bool($value) ? ($value ? '1' : '0') : trim((string)$value);
        }

        $head = $merged['head'];
        if ($head === '') {
            $head = '云岚档案局';
        }
        $title = $merged['title'];
        if ($title === '') {
            $title = '卷宗清单';
        }
        $password = trim($merged['password']);
        if ($password === '' || strtolower($password) === 'null') {
            $password = 'null';
        }
        $bkg1 = trim($merged['bkg1']);
        if ($bkg1 === '' || strtolower($bkg1) === 'null') {
            $bkg1 = 'null';
        }
        $bkg2 = trim($merged['bkg2']);
        if ($bkg2 === '' || strtolower($bkg2) === 'null') {
            $bkg2 = 'null';
        }
        $passwordHint = $merged['password_hint'];
        $tagline = $merged['tagline'];
        $footer = $merged['footer'];
        $accent = strtolower($merged['accent']);
        $layout = strtolower($merged['layout']);
        $sortBy = strtolower($merged['sort_by']);
        if ($accent === '') {
            $accent = 'gold';
        }
        if ($layout === '') {
            $layout = 'list';
        }
        if ($sortBy === '') {
            $sortBy = 'time';
        }

        foreach ([
            [$head, 200], [$title, 200], [$password, 200], [$bkg1, 255], [$bkg2, 255],
            [$passwordHint, 120], [$tagline, 200], [$footer, 200],
        ] as [$value, $limit]) {
            if (mb_strlen($value) > $limit || preg_match('/[\r\n]/', $value)) {
                return ['success' => false, 'message' => '配置内容过长或包含换行'];
            }
        }
        if (!Validator::safeRelativeAsset($bkg1) || !Validator::safeRelativeAsset($bkg2)) {
            return ['success' => false, 'message' => '背景地址不合法'];
        }
        if (!in_array($accent, self::ACCENTS, true)) {
            $accent = 'gold';
        }
        if (!in_array($layout, self::LAYOUTS, true)) {
            $layout = 'list';
        }
        if (!in_array($sortBy, self::SORTS, true)) {
            $sortBy = 'time';
        }
        $showMeta = self::boolFlag($merged['show_meta']);
        $showNotice = self::boolFlag($merged['show_notice']);
        $allowPreview = self::boolFlag($merged['allow_preview']);

        $noticeResult = self::parseNoticeInput($provided['notice'] ?? $merged['notice']);
        if (!$noticeResult['ok']) {
            return ['success' => false, 'message' => '公告格式不正确'];
        }

        $values = [
            'head' => $head,
            'title' => $title,
            'password' => $password,
            'password_hint' => $passwordHint,
            'bkg1' => $bkg1,
            'bkg2' => $bkg2,
            'notice' => $noticeResult['json'],
            'tagline' => $tagline,
            'footer' => $footer,
            'accent' => $accent,
            'layout' => $layout,
            'sort_by' => $sortBy,
            'show_meta' => $showMeta,
            'show_notice' => $showNotice,
            'allow_preview' => $allowPreview,
        ];
        try {
            $ok = (new ShareSpaceRepository())->upsert($uid, $values);
        } catch (\Throwable $e) {
            Logger::error('share config save failed: ' . $e->getMessage());
            return ['success' => false, 'message' => '保存失败，请稍后重试'];
        }
        if ($ok) {
            AuditService::record(
                'share_config_save',
                'user',
                $uid,
                $uid,
                'password=' . ($password === 'null' ? 'no' : 'yes') . ' accent=' . $accent . ' layout=' . $layout . ' sort=' . $sortBy
            );
            return ['success' => true, 'message' => '保存成功'];
        }
        return ['success' => false, 'message' => '保存失败，请稍后重试'];
    }

    private static function boolFlag(mixed $value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        $str = strtolower(trim((string)$value));
        return in_array($str, ['1', 'true', 'on', 'yes'], true) ? 1 : 0;
    }

    /**
     * @return array{ok:bool,json:string}
     */
    private static function parseNoticeInput(mixed $input): array
    {
        $rawItems = [];
        if (is_array($input)) {
            foreach ($input as $item) {
                if (is_array($item)) {
                    $rawItems[] = [(string)($item[0] ?? ($item['title'] ?? '')), (string)($item[1] ?? ($item['content'] ?? ''))];
                }
            }
        } elseif (is_string($input)) {
            foreach (explode("\n", $input) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $parts = explode('||', $line, 2);
                $rawItems[] = [trim((string)($parts[0] ?? '')), trim((string)($parts[1] ?? ''))];
            }
        } else {
            return ['ok' => false, 'json' => '[]'];
        }
        if (count($rawItems) > 100) {
            return ['ok' => false, 'json' => '[]'];
        }
        $notice = [];
        foreach ($rawItems as [$title, $content]) {
            $title = mb_substr(trim($title), 0, 60, 'UTF-8');
            $content = mb_substr(trim($content), 0, 300, 'UTF-8');
            if ($title === '' && $content === '') {
                continue;
            }
            $notice[] = [$title, $content];
        }
        return ['ok' => true, 'json' => (string)json_encode($notice, JSON_UNESCAPED_UNICODE)];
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
        $dirRepo = new DirectoryRepository();
        if ($pathId !== '/' && $dirRepo->findOwned($uid, $pathId) === null) {
            $pathId = '/';
        }
        $folders = $dirRepo->listChildren($uid, $pathId);
        $files = (new FileRepository())->listPublicByOwnerAndDir($uid, $pathId);
        $sortBy = (string)$raw['sort_by'];
        if ($sortBy === 'name') {
            usort($folders, static fn (array $a, array $b): int => strnatcasecmp((string)$a['names'], (string)$b['names']));
            usort($files, static fn (array $a, array $b): int => strnatcasecmp((string)$a['names'], (string)$b['names']));
        } elseif ($sortBy === 'size') {
            usort($files, static fn (array $a, array $b): int => (float)($b['sizes'] ?? 0) <=> (float)($a['sizes'] ?? 0));
        }
        return [
            'uid' => $uid,
            'head' => ($raw['head'] === '' || $raw['head'] === 'null') ? '云岚档案局' : $raw['head'],
            'title' => ($raw['title'] === '' || $raw['title'] === 'null') ? '卷宗清单' : $raw['title'],
            'password' => ($raw['password'] ?? 'null') === '' ? 'null' : ($raw['password'] ?? 'null'),
            'password_hint' => (string)$raw['password_hint'],
            'bkg1' => (!empty($raw['bkg1']) && $raw['bkg1'] !== 'null') ? $raw['bkg1'] : '/ast/photo/background1.jpeg',
            'bkg2' => (!empty($raw['bkg2']) && $raw['bkg2'] !== 'null') ? $raw['bkg2'] : '/ast/photo/background1.jpeg',
            'notice' => $config['notice'],
            'tagline' => (string)$raw['tagline'],
            'footer' => (string)$raw['footer'],
            'accent' => (string)$raw['accent'],
            'layout' => (string)$raw['layout'],
            'sort_by' => $sortBy,
            'show_meta' => (string)$raw['show_meta'] === '1',
            'show_notice' => (string)$raw['show_notice'] === '1',
            'allow_preview' => (string)$raw['allow_preview'] === '1',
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
     * 创建单个文件/目录分享链接（保留原有调用签名）。
     *
     * @param array{expires_in?:int|string,expires_at?:string,password?:string,permission?:string,audience?:string} $options
     * @return array{ok:bool,message:string,id?:int,token?:string,url?:string,items_count?:int}
     */
    public static function createLink(string $userId, string $resourceType, string $resourceId, array $options = []): array
    {
        return self::createBundle(
            $userId,
            [['resource_type' => $resourceType, 'resource_id' => $resourceId]],
            $options
        );
    }

    /**
     * 创建分享链接（支持多文件/多目录）。
     * @param array<int,mixed> $rawItems 元素可为 ['resource_type'=>..., 'resource_id'=>...]、['type'=>..., 'id'=>...] 或 'file:id'
     * @param array<string,mixed> $options
     * @return array{ok:bool,message:string,id?:int,token?:string,url?:string,items_count?:int}
     */
    public static function createBundle(string $userId, array $rawItems, array $options = []): array
    {
        $parsed = self::normalizeRawItems($rawItems);
        if ($parsed === null) {
            return ['ok' => false, 'message' => '分享对象格式不正确'];
        }
        if (count($parsed) > self::MAX_SHARE_ITEMS) {
            return ['ok' => false, 'message' => '单条分享最多选择 ' . self::MAX_SHARE_ITEMS . ' 个对象'];
        }
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $items = [];
        $seen = [];
        foreach ($parsed as [$type, $id]) {
            if (!in_array($type, ['file', 'dir'], true)) {
                return ['ok' => false, 'message' => '不支持的分享对象类型'];
            }
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
                return ['ok' => false, 'message' => '分享对象不存在'];
            }
            $key = $type . ':' . $id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if ($type === 'file') {
                if ($fileRepo->findOwned($userId, $id) === null) {
                    return ['ok' => false, 'message' => '文件不存在或无权分享'];
                }
            } elseif ($dirRepo->findOwned($userId, $id) === null) {
                return ['ok' => false, 'message' => '目录不存在或无权分享'];
            }
            $items[] = ['resource_type' => $type, 'resource_id' => $id];
        }
        if (!$items) {
            return ['ok' => false, 'message' => '请选择要分享的对象'];
        }
        $count = count($items);
        $resourceType = $count === 1 ? $items[0]['resource_type'] : 'bundle';
        $resourceId = $count === 1 ? $items[0]['resource_id'] : '';

        $permission = strtolower(trim((string)($options['permission'] ?? 'download')));
        if (!in_array($permission, ['view', 'download'], true)) {
            $permission = 'download';
        }
        $audience = strtolower(trim((string)($options['audience'] ?? 'public')));
        if ($audience === 'all') {
            $audience = 'public';
        }
        if (!in_array($audience, self::AUDIENCES, true)) {
            return ['ok' => false, 'message' => '开放对象设置无效'];
        }
        $expiry = self::resolveExpiry($options);
        if (!$expiry['ok']) {
            return ['ok' => false, 'message' => $expiry['message']];
        }
        $password = trim((string)($options['password'] ?? ''));
        $passwordHash = null;
        if ($password !== '') {
            if (strlen($password) < 4 || strlen($password) > 64) {
                return ['ok' => false, 'message' => '访问密码长度需为 4-64 位'];
            }
            $passwordHash = Password::hash($password);
        }

        $token = bin2hex(random_bytes(16));
        $repo = new ShareRepository();
        try {
            $id = $repo->createWithItems([
                'user_id' => $userId,
                'resource_type' => $resourceType,
                'resource_id' => $resourceId,
                'token' => $token,
                'password_hash' => $passwordHash,
                'expires_at' => $expiry['expires_at'],
                'permission' => $permission,
                'audience' => $audience,
            ], $items);
        } catch (\Throwable $e) {
            Logger::error('share link create failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '分享链接创建失败，请稍后重试'];
        }
        AuditService::record(
            'share_link_create',
            'share',
            (string)$id,
            $userId,
            'items=' . $count . ' perm=' . $permission . ' audience=' . $audience
                . ' expires=' . ($expiry['expires_at'] ?? 'never') . ' pwd=' . ($passwordHash !== null ? 'yes' : 'no')
        );
        return [
            'ok' => true,
            'message' => $count > 1 ? '分享链接已创建（共 ' . $count . ' 项）' : '分享链接已创建',
            'id' => $id,
            'token' => $token,
            'url' => self::linkUrl($token),
            'items_count' => $count,
        ];
    }

    /**
     * @param array<int,mixed> $rawItems
     * @return array<int,array{0:string,1:string}>|null
     */
    private static function normalizeRawItems(array $rawItems): ?array
    {
        $out = [];
        foreach ($rawItems as $item) {
            if (is_string($item)) {
                $parts = explode(':', trim($item), 2);
                if (count($parts) !== 2) {
                    return null;
                }
                $out[] = [strtolower(trim($parts[0])), trim($parts[1])];
                continue;
            }
            if (!is_array($item)) {
                return null;
            }
            $type = strtolower(trim((string)($item['resource_type'] ?? ($item['type'] ?? ''))));
            $id = trim((string)($item['resource_id'] ?? ($item['id'] ?? '')));
            $out[] = [$type, $id];
        }
        return $out;
    }

    /**
     * @return array{ok:bool,expires_at:?string,message:string}
     */
    private static function resolveExpiry(array $options, int $defaultDays = 7): array
    {
        if (array_key_exists('expires_at', $options)) {
            $raw = $options['expires_at'];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                return ['ok' => true, 'expires_at' => null, 'message' => ''];
            }
            if (!is_string($raw)) {
                return ['ok' => false, 'expires_at' => null, 'message' => '有效期格式不正确'];
            }
            $ts = strtotime(trim($raw));
            if ($ts === false) {
                return ['ok' => false, 'expires_at' => null, 'message' => '有效期格式不正确'];
            }
            if ($ts <= time() || $ts > time() + 366 * 86400) {
                return ['ok' => false, 'expires_at' => null, 'message' => '有效期需在未来 366 天内'];
            }
            return ['ok' => true, 'expires_at' => date('Y-m-d H:i:s', $ts), 'message' => ''];
        }
        $days = $options['expires_in'] ?? $defaultDays;
        if (!is_numeric($days)) {
            return ['ok' => false, 'expires_at' => null, 'message' => '有效期格式不正确'];
        }
        $days = (int)$days;
        if ($days < 0 || $days > 366) {
            return ['ok' => false, 'expires_at' => null, 'message' => '有效期需为 0（永久）或 1-366 天'];
        }
        return [
            'ok' => true,
            'expires_at' => $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null,
            'message' => '',
        ];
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
     * 分享链接对象清单（新链接读取 share_link_items；旧单对象链接回退 shares 列）。
     * @return array<int,array{resource_type:string,resource_id:string}>
     */
    public static function itemsOfLink(array $row): array
    {
        $shareId = (int)($row['id'] ?? 0);
        if ($shareId > 0) {
            $items = (new ShareRepository())->itemsByShareId($shareId);
            if ($items) {
                return array_map(static fn (array $item): array => [
                    'resource_type' => (string)$item['resource_type'],
                    'resource_id' => (string)$item['resource_id'],
                ], $items);
            }
        }
        $type = (string)($row['resource_type'] ?? '');
        $id = (string)($row['resource_id'] ?? '');
        if (in_array($type, ['file', 'dir'], true) && $id !== '') {
            return [['resource_type' => $type, 'resource_id' => $id]];
        }
        return [];
    }

    /**
     * 控制台分享链接列表（含状态、对象名、开放对象与对象数量）。
     * @return array<int,array<string,mixed>>
     */
    public static function listLinks(string $userId): array
    {
        $rows = (new ShareRepository())->listByUser($userId);
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        foreach ($rows as &$row) {
            $status = self::linkStatus($row);
            $items = self::itemsOfLink($row);
            $validCount = 0;
            $firstValidName = '';
            foreach ($items as $item) {
                if ($item['resource_type'] === 'file') {
                    $obj = $fileRepo->findOwned($userId, $item['resource_id']);
                } else {
                    $obj = $dirRepo->findOwned($userId, $item['resource_id']);
                }
                if ($obj !== null) {
                    $validCount++;
                    if ($firstValidName === '') {
                        $firstValidName = (string)$obj['names'];
                    }
                }
            }
            if ($status === 'active' && $validCount === 0) {
                $status = 'invalid';
            }
            $count = count($items);
            $name = '（对象已删除）';
            if ($validCount > 0) {
                $name = $count > 1 ? $firstValidName . ' 等 ' . $count . ' 项' : $firstValidName;
            }
            $row['status'] = $status;
            $row['resource_name'] = $name;
            $row['url'] = self::linkUrl((string)$row['token']);
            $row['requires_password'] = !empty($row['password_hash']);
            $row['item_count'] = $count;
            $row['audience'] = self::linkAudience($row);
            $row['permission'] = strtolower((string)($row['permission'] ?? 'download')) === 'view' ? 'view' : 'download';
        }
        unset($row);
        return $rows;
    }

    /**
     * 解析分享链接状态与资源（支持多对象）。
     * @return array<string,mixed>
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
        $items = self::itemsOfLink($row);
        $fileRepo = new FileRepository();
        $dirRepo = new DirectoryRepository();
        $valid = [];
        foreach ($items as $item) {
            if ($item['resource_type'] === 'file') {
                $file = $fileRepo->findOwned($owner, $item['resource_id']);
                if ($file !== null) {
                    $valid[] = ['resource_type' => 'file', 'resource_id' => (string)$file['id'], 'file' => $file, 'name' => (string)$file['names']];
                }
            } elseif ($item['resource_type'] === 'dir') {
                $dir = $dirRepo->findOwned($owner, $item['resource_id']);
                if ($dir !== null) {
                    $valid[] = ['resource_type' => 'dir', 'resource_id' => (string)$dir['id'], 'dir' => $dir, 'name' => (string)$dir['names']];
                }
            }
        }
        if (!$valid) {
            return ['state' => 'invalid', 'row' => $row];
        }
        $out = ['state' => 'active', 'row' => $row, 'items' => $valid];
        if (count($valid) === 1 && count($items) === 1) {
            $first = $valid[0];
            $out['name'] = $first['name'];
            if ($first['resource_type'] === 'file') {
                $out['file'] = $first['file'];
            } else {
                $out['dir'] = $first['dir'];
            }
        } else {
            $out['name'] = $valid[0]['name'] . ' 等 ' . count($items) . ' 项';
        }
        return $out;
    }

    public static function linkRequiresPassword(array $row): bool
    {
        return !empty($row['password_hash']);
    }

    public static function linkAudience(array $row): string
    {
        $audience = strtolower((string)($row['audience'] ?? 'public'));
        return $audience === 'login' ? 'login' : 'public';
    }

    /** 开放对象校验：仅登录用户开放的链接，匿名访客不可查看/预览/下载。 */
    public static function linkAccessAllowed(array $row, ?string $viewerUid): bool
    {
        if (self::linkAudience($row) !== 'login') {
            return true;
        }
        return $viewerUid !== null && $viewerUid !== '';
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
        if ($input === '' || !Password::verify($input, (string)$row['password_hash'])) {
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
     * 修改分享链接：开放对象、权限模型、有效期、访问密码。
     * 只更新请求中出现的字段；密码留空保持不变，clear_password=1 清除密码。
     * @param array<string,mixed> $options
     * @return array{ok:bool,message:string}
     */
    public static function updateLink(string $userId, int $id, array $options): array
    {
        if ($id <= 0) {
            return ['ok' => false, 'message' => '无效的分享编号'];
        }
        $repo = new ShareRepository();
        $row = $repo->findOwnedById($userId, $id);
        if ($row === null) {
            return ['ok' => false, 'message' => '分享链接不存在或无权修改'];
        }
        if (!empty($row['revoked_at'])) {
            return ['ok' => false, 'message' => '已撤销的分享链接不可修改'];
        }
        $fields = [];
        $audit = [];
        if (array_key_exists('audience', $options)) {
            $audience = strtolower(trim((string)$options['audience']));
            if ($audience === 'all') {
                $audience = 'public';
            }
            if (!in_array($audience, self::AUDIENCES, true)) {
                return ['ok' => false, 'message' => '开放对象设置无效'];
            }
            $fields['audience'] = $audience;
            $audit[] = 'audience=' . $audience;
        }
        if (array_key_exists('permission', $options)) {
            $permission = strtolower(trim((string)$options['permission']));
            if (!in_array($permission, ['view', 'download'], true)) {
                return ['ok' => false, 'message' => '访问权限设置无效'];
            }
            $fields['permission'] = $permission;
            $audit[] = 'perm=' . $permission;
        }
        if (array_key_exists('expires_at', $options) || array_key_exists('expires_in', $options)) {
            $expiry = self::resolveExpiry($options);
            if (!$expiry['ok']) {
                return ['ok' => false, 'message' => $expiry['message']];
            }
            $fields['expires_at'] = $expiry['expires_at'];
            $audit[] = 'expires=' . ($expiry['expires_at'] ?? 'never');
        }
        if (!empty($options['clear_password'])) {
            $fields['password_hash'] = null;
            $audit[] = 'pwd=clear';
        } elseif (array_key_exists('password', $options)) {
            $password = trim((string)$options['password']);
            if ($password !== '') {
                if (strlen($password) < 4 || strlen($password) > 64) {
                    return ['ok' => false, 'message' => '访问密码长度需为 4-64 位'];
                }
                $fields['password_hash'] = Password::hash($password);
                $audit[] = 'pwd=set';
            }
        }
        if (!$fields) {
            return ['ok' => false, 'message' => '没有可更新的分享设置'];
        }
        try {
            $ok = $repo->updateSettings($userId, $id, $fields);
        } catch (\Throwable $e) {
            Logger::error('share link update failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => '分享链接更新失败，请稍后重试'];
        }
        if (!$ok) {
            return ['ok' => false, 'message' => '分享链接不存在或无权修改'];
        }
        AuditService::record('share_link_update', 'share', (string)$id, $userId, implode(' ', $audit));
        return ['ok' => true, 'message' => '分享链接设置已更新'];
    }

    /**
     * 判断文件是否属于该链接可访问范围（任意文件对象，或任意目录对象下的后代文件）。
     */
    public static function linkAllowsFile(array $row, array $file): bool
    {
        $owner = (string)$row['user_id'];
        if ((string)($file['froms'] ?? '') !== $owner || empty($file['id'])) {
            return false;
        }
        $items = self::itemsOfLink($row);
        $dirRepo = null;
        foreach ($items as $item) {
            if ($item['resource_type'] === 'file') {
                if ($item['resource_id'] === (string)$file['id']) {
                    return true;
                }
                continue;
            }
            if ($item['resource_type'] !== 'dir') {
                continue;
            }
            $rootId = $item['resource_id'];
            $fileDir = (string)($file['isdic'] ?? '/');
            if ($fileDir === $rootId) {
                return true;
            }
            $dirRepo = $dirRepo ?? new DirectoryRepository();
            if ($dirRepo->findOwned($owner, $rootId) === null) {
                continue;
            }
            try {
                if ($dirRepo->isDescendantOf(Database::pdo(), $owner, $fileDir, $rootId)) {
                    return true;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return false;
    }

    /**
     * 分享链接清单：
     * - 单目录链接：保持原有目录浏览结构（root=current=目录 id）；
     * - 多对象链接 / 单文件链接：根层展示所选对象，进入目录后展示该目录内容。
     * @return array<string,mixed>
     */
    public static function linkListing(array $row, string $requestedDir = ''): array
    {
        $owner = (string)$row['user_id'];
        $items = self::itemsOfLink($row);
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();
        if (count($items) === 1 && $items[0]['resource_type'] === 'dir') {
            $root = $items[0]['resource_id'];
            $current = $root;
            if ($requestedDir !== '' && $requestedDir !== $root && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $requestedDir)) {
                $isDescendant = $dirRepo->findOwned($owner, $requestedDir) !== null
                    && $dirRepo->isDescendantOf(Database::pdo(), $owner, $requestedDir, $root);
                if ($isDescendant) {
                    $current = $requestedDir;
                }
            }
            return [
                'folders' => $dirRepo->listChildren($owner, $current),
                'files' => $fileRepo->listPublicByOwnerAndDir($owner, $current),
                'current' => $current,
                'root' => $root,
            ];
        }
        if ($requestedDir !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $requestedDir)) {
            $allowed = false;
            foreach ($items as $item) {
                if ($item['resource_type'] !== 'dir') {
                    continue;
                }
                if ($requestedDir === $item['resource_id']) {
                    $allowed = true;
                    break;
                }
                if ($dirRepo->findOwned($owner, $item['resource_id']) !== null
                    && $dirRepo->findOwned($owner, $requestedDir) !== null
                    && $dirRepo->isDescendantOf(Database::pdo(), $owner, $requestedDir, $item['resource_id'])) {
                    $allowed = true;
                    break;
                }
            }
            if ($allowed) {
                return [
                    'folders' => $dirRepo->listChildren($owner, $requestedDir),
                    'files' => $fileRepo->listPublicByOwnerAndDir($owner, $requestedDir),
                    'current' => $requestedDir,
                    'root' => '',
                    'bundle' => true,
                ];
            }
        }
        $folders = [];
        $files = [];
        foreach ($items as $item) {
            if ($item['resource_type'] === 'dir') {
                $dir = $dirRepo->findOwned($owner, $item['resource_id']);
                if ($dir !== null) {
                    $folders[] = $dir;
                }
            } elseif ($item['resource_type'] === 'file') {
                $file = $fileRepo->findOwned($owner, $item['resource_id']);
                if ($file !== null) {
                    $files[] = $file;
                }
            }
        }
        return [
            'folders' => $folders,
            'files' => $files,
            'current' => '',
            'root' => '',
            'bundle' => true,
        ];
    }
}

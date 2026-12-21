<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\UserRepository;
use App\Storage\LocalStorage;
use App\Storage\StorageInterface;
use App\Storage\StorageManager;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Logger;
use App\Support\Password;
use App\Support\RateLimiter;
use App\Support\RedisClient;
use App\Support\Security;
use App\Support\Validator;

/**
 * WebDAV 基础协议（P3 F-11）
 * - Basic 鉴权（用户账号密码，兼容历史哈希并自动升级 bcrypt）
 * - 方法：OPTIONS / PROPFIND / PROPPATCH / GET / HEAD / PUT / DELETE / MKCOL / COPY / MOVE / LOCK / UNLOCK
 * - 权限：仅能访问自己的目录树；所有 DB 查询按 uid 过滤，路径段严格白名单
 * - 复用存储适配器（本地 / S3）、配额校验、软删除与上传安全校验
 */
final class WebDavService
{
    /** 默认 100MB；实际生效值复用后台「上传限制」配置（与浏览器/代理上传一致）。 */
    public const MAX_PUT_BYTES = 104857600; // 100MB
    public const MAX_COPY_BYTES = 104857600;

    private static function maxBytes(): int
    {
        return \App\Services\UploadService::maxUploadBytes();
    }

    /**
     * @return array{ok:bool,status:int,uid:string,message:string}
     */
    public static function authenticate(string $username, string $password, string $ip): array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            return ['ok' => false, 'status' => 401, 'uid' => '', 'message' => '需要 WebDAV 账号密码'];
        }
        // 仅失败计数，避免 WebDAV 客户端挂载目录时正常高频请求被限流
        if (RateLimiter::exceeded('dav_auth_fail', $ip, 20)) {
            return ['ok' => false, 'status' => 429, 'uid' => '', 'message' => '尝试过于频繁，请稍后再试'];
        }
        $repo = new UserRepository();
        $row = $repo->findByUsername($username);
        if ($row === null) {
            RateLimiter::allow('dav_auth_fail', $ip, 20, 300);
            AuditService::record('dav_auth', 'dav', $username, null, 'failed');
            return ['ok' => false, 'status' => 401, 'uid' => '', 'message' => '账号或密码错误'];
        }
        // 缓存已校验成功凭证 300 秒（key 含当前 password hash，改密后旧缓存自然失效）
        $cacheKey = 'csd:dav_auth:' . hash('sha256', (string)$row['id'] . '|' . (string)$row['password'] . '|' . $password);
        try {
            if (RedisClient::connection()->get($cacheKey) === '1') {
                return ['ok' => true, 'status' => 200, 'uid' => (string)$row['id'], 'message' => 'ok'];
            }
        } catch (\Throwable $e) {
            // Redis 不可用时回退为直接校验
        }
        $pdo = Database::pdo();
        if (!Password::verifyAndUpgrade($pdo, 'user', 'id', (string)$row['id'], $password, (string)$row['password'])) {
            RateLimiter::allow('dav_auth_fail', $ip, 20, 300);
            AuditService::record('dav_auth', 'dav', $username, null, 'failed');
            return ['ok' => false, 'status' => 401, 'uid' => '', 'message' => '账号或密码错误'];
        }
        try {
            RedisClient::connection()->setex($cacheKey, 300, '1');
        } catch (\Throwable $e) {
            // ignore
        }
        return ['ok' => true, 'status' => 200, 'uid' => (string)$row['id'], 'message' => 'ok'];
    }

    /**
     * @param array<string,string> $headers 小写 header 名
     * @return array{status:int,headers:array<string,string>,body:string,stream?:array{storage:StorageInterface,key:string}}
     */
    public static function dispatch(string $method, string $rawPath, string $uid, array $headers, string $body = ''): array
    {
        $method = strtoupper($method);
        $parsed = self::parsePath($rawPath);
        if (!$parsed['ok']) {
            return self::response(400, ['Content-Type' => 'text/plain; charset=utf-8'], $parsed['error']);
        }
        $segments = $parsed['segments'];
        try {
            return match ($method) {
                'OPTIONS' => self::response(200, self::davHeaders(['Allow' => 'OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK']), ''),
                'PROPFIND' => self::handlePropfind($uid, $segments, $headers),
                'PROPPATCH' => self::handleProppatch($uid, $segments),
                'GET', 'HEAD' => self::handleGet($uid, $segments, $method === 'HEAD'),
                'PUT' => self::handlePut($uid, $segments, $headers, $body),
                'DELETE' => self::handleDelete($uid, $segments),
                'MKCOL' => self::handleMkcol($uid, $segments, $body),
                'COPY' => self::handleCopyMove($uid, $segments, $headers, false),
                'MOVE' => self::handleCopyMove($uid, $segments, $headers, true),
                'LOCK' => self::handleLock($segments),
                'UNLOCK' => self::response(204, self::davHeaders(), ''),
                default => self::response(405, self::davHeaders(['Allow' => 'OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK']), 'Method Not Allowed'),
            };
        } catch (\Throwable $e) {
            Logger::error('webdav error: ' . $e->getMessage(), ['method' => $method, 'path' => $rawPath]);
            return self::response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Internal Server Error');
        }
    }

    /** @return array{ok:bool,segments:array<int,string>,error:string} */
    private static function parsePath(string $rawPath): array
    {
        if ($rawPath === '/dav' || $rawPath === '/dav/') {
            return ['ok' => true, 'segments' => [], 'error' => ''];
        }
        if (!str_starts_with($rawPath, '/dav/')) {
            return ['ok' => false, 'segments' => [], 'error' => 'invalid dav path'];
        }
        $rel = substr($rawPath, 5);
        $segments = [];
        foreach (explode('/', $rel) as $rawSegment) {
            if ($rawSegment === '') {
                continue;
            }
            $segment = rawurldecode($rawSegment);
            if ($segment === '' || $segment === '.' || $segment === '..'
                || str_contains($segment, '/') || str_contains($segment, '\\')
                || str_contains($segment, "\0") || !Validator::fileName($segment)) {
                return ['ok' => false, 'segments' => [], 'error' => 'invalid dav path segment'];
            }
            $segments[] = $segment;
            if (count($segments) > 30) {
                return ['ok' => false, 'segments' => [], 'error' => 'dav path too deep'];
            }
        }
        return ['ok' => true, 'segments' => $segments, 'error' => ''];
    }

    /**
     * @return array{type:string,id:string,parent:string,name:string,row:?array<string,mixed>,dirId:string}
     */
    private static function resolve(string $uid, array $segments): array
    {
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();
        if (!$segments) {
            return ['type' => 'dir', 'id' => '/', 'parent' => '/', 'name' => 'dav', 'row' => null, 'dirId' => '/'];
        }
        $cursor = '/';
        $last = count($segments) - 1;
        for ($i = 0; $i < $last; $i++) {
            $child = $dirRepo->findActiveChildByName($uid, $cursor, $segments[$i]);
            if ($child === null) {
                return ['type' => 'missing', 'id' => '', 'parent' => $cursor, 'name' => $segments[$last], 'row' => null, 'dirId' => $cursor];
            }
            $cursor = (string)$child['id'];
        }
        $name = $segments[$last];
        $dir = $dirRepo->findActiveChildByName($uid, $cursor, $name);
        if ($dir !== null) {
            return ['type' => 'dir', 'id' => (string)$dir['id'], 'parent' => $cursor, 'name' => $name, 'row' => $dir, 'dirId' => (string)$dir['id']];
        }
        $file = $fileRepo->findActiveByOwnerDirName($uid, $cursor, $name);
        if ($file !== null) {
            return ['type' => 'file', 'id' => (string)$file['id'], 'parent' => $cursor, 'name' => $name, 'row' => $file, 'dirId' => $cursor];
        }
        return ['type' => 'missing', 'id' => '', 'parent' => $cursor, 'name' => $name, 'row' => null, 'dirId' => $cursor];
    }

    /** @return array{ok:bool,parentId:string,name:string,status:int} */
    private static function resolveParent(string $uid, array $segments): array
    {
        if (!$segments) {
            return ['ok' => false, 'parentId' => '', 'name' => '', 'status' => 405];
        }
        $name = $segments[array_key_last($segments)];
        $parentSegments = array_slice($segments, 0, -1);
        $parent = self::resolve($uid, $parentSegments);
        if ($parent['type'] === 'missing') {
            return ['ok' => false, 'parentId' => '', 'name' => $name, 'status' => 409];
        }
        if ($parent['type'] !== 'dir') {
            return ['ok' => false, 'parentId' => '', 'name' => $name, 'status' => 409];
        }
        return ['ok' => true, 'parentId' => $parent['id'], 'name' => $name, 'status' => 200];
    }

    private static function handlePropfind(string $uid, array $segments, array $headers): array
    {
        $target = self::resolve($uid, $segments);
        if ($target['type'] === 'missing') {
            return self::response(404, ['Content-Type' => 'application/xml; charset=utf-8'], self::xmlError('not found'));
        }
        $depth = strtolower(trim((string)($headers['depth'] ?? '1')));
        if ($depth === 'infinity') {
            $depth = '1';
        }
        $baseHref = self::href($segments, $target['type'] === 'dir');
        $entries = [['href' => $baseHref, 'type' => $target['type'], 'name' => $target['name'], 'row' => $target['row']]];
        if ($target['type'] === 'dir' && $depth !== '0') {
            $dirRepo = new DirectoryRepository();
            $fileRepo = new FileRepository();
            foreach ($dirRepo->listChildren($uid, $target['id']) as $dir) {
                $entries[] = [
                    'href' => self::childHref($segments, (string)$dir['names'], true),
                    'type' => 'dir',
                    'name' => (string)$dir['names'],
                    'row' => $dir,
                ];
            }
            foreach ($fileRepo->listByOwnerAndDir($uid, $target['id']) as $file) {
                $entries[] = [
                    'href' => self::childHref($segments, (string)$file['names'], false),
                    'type' => 'file',
                    'name' => (string)$file['names'],
                    'row' => $file,
                ];
            }
        }
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<D:multistatus xmlns:D="DAV:">' . "\n";
        foreach ($entries as $entry) {
            $xml .= self::propfindEntry($entry['href'], $entry['name'], $entry['type'], $entry['row']) . "\n";
        }
        $xml .= '</D:multistatus>';
        return self::response(207, ['Content-Type' => 'application/xml; charset=utf-8'], $xml);
    }

    private static function handleProppatch(string $uid, array $segments): array
    {
        $target = self::resolve($uid, $segments);
        if ($target['type'] === 'missing') {
            return self::response(404, self::davHeaders(), 'Not Found');
        }
        $href = self::href($segments, $target['type'] === 'dir');
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<D:multistatus xmlns:D="DAV:"><D:response><D:href>' . self::x($href) . '</D:href>'
            . '<D:propstat><D:prop/><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response></D:multistatus>';
        return self::response(207, ['Content-Type' => 'application/xml; charset=utf-8'], $xml);
    }

    private static function handleGet(string $uid, array $segments, bool $headOnly): array
    {
        $target = self::resolve($uid, $segments);
        if ($target['type'] === 'missing') {
            return self::response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
        }
        if ($target['type'] !== 'file' || $target['row'] === null) {
            return self::response(405, self::davHeaders(), 'Method Not Allowed');
        }
        $row = $target['row'];
        $size = StorageManager::sizeOfRecord((string)$row['asets']);
        if ($size === null) {
            return self::response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
        }
        $modified = strtotime((string)($row['timei'] ?? '')) ?: time();
        $headersOut = self::davHeaders([
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string)$size,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $modified) . ' GMT',
            'ETag' => '"' . $row['id'] . '-' . $size . '-' . $modified . '"',
            'Accept-Ranges' => 'bytes',
        ]);
        if ($headOnly) {
            return ['status' => 200, 'headers' => $headersOut, 'body' => ''];
        }
        $targetInfo = StorageManager::forRecord((string)$row['asets']);
        return [
            'status' => 200,
            'headers' => $headersOut,
            'body' => '',
            'stream' => ['storage' => $targetInfo['storage'], 'key' => $targetInfo['key']],
        ];
    }

    private static function handlePut(string $uid, array $segments, array $headers, string $body): array
    {
        if (!$segments) {
            return self::response(405, self::davHeaders(), 'Method Not Allowed');
        }
        $contentLength = isset($headers['content-length']) ? (int)$headers['content-length'] : 0;
        $limit = self::maxBytes();
        if ($contentLength > $limit || strlen($body) > $limit) {
            return self::response(413, ['Content-Type' => 'text/plain; charset=utf-8'], '文件超过 ' . intdiv($limit, 1048576) . ' MB 限制');
        }
        if ($contentLength > 0 && strlen($body) !== $contentLength) {
            return self::response(400, ['Content-Type' => 'text/plain; charset=utf-8'], 'Content-Length 与请求体不一致');
        }
        $parent = self::resolveParent($uid, $segments);
        if (!$parent['ok']) {
            return self::response($parent['status'], self::davHeaders(), $parent['status'] === 409 ? 'Conflict' : 'Method Not Allowed');
        }
        $name = $parent['name'];
        $safe = UploadService::validateIncoming($name, substr($body, 0, 64));
        if (!$safe['ok']) {
            return self::response(415, ['Content-Type' => 'text/plain; charset=utf-8'], $safe['message']);
        }
        $dirRepo = new DirectoryRepository();
        if ($dirRepo->findActiveChildByName($uid, $parent['parentId'], $name) !== null) {
            return self::response(405, self::davHeaders(), '存在同名目录');
        }
        $fileRepo = new FileRepository();
        $existing = $fileRepo->findActiveByOwnerDirName($uid, $parent['parentId'], $name);
        $result = self::storeContent($uid, $parent['parentId'], $name, $body, $existing);
        if (!$result['ok']) {
            return self::response($result['status'], ['Content-Type' => 'text/plain; charset=utf-8'], $result['message']);
        }
        return self::response($result['created'] ? 201 : 204, self::davHeaders(), '');
    }

    /**
     * 写入文件内容（新建或覆盖）并维护配额与存储。
     * @param array<string,mixed>|null $existing
     * @return array{ok:bool,status:int,message:string,created:bool,fileId?:string}
     */
    private static function storeContent(string $uid, string $dirId, string $name, string $body, ?array $existing, ?string $fileIdOverride = null): array
    {
        $bytes = strlen($body);
        $driver = StorageManager::forUpload($bytes);
        $fileId = $fileIdOverride ?? ($existing !== null ? (string)$existing['id'] : UploadService::generateFileId());
        $suffix = $existing !== null ? '_' . bin2hex(random_bytes(3)) : '';
        $storageKey = $driver['name'] === 's3'
            ? $fileId . $suffix . '_' . $name
            : $uid . '/' . $fileId . $suffix . '_' . $name;
        $written = false;
        try {
            if ($driver['name'] === 's3') {
                $storage = StorageManager::s3();
                $uploadId = $storage->beginMultipart($storageKey);
                try {
                    $part = $storage->uploadPart($storageKey, $uploadId, 1, $body);
                    $storage->completeMultipart($storageKey, $uploadId, [$part]);
                } catch (\Throwable $e) {
                    $storage->abortMultipart($storageKey, $uploadId);
                    throw $e;
                }
                $asets = 's3::>' . $storageKey;
            } else {
                $local = StorageManager::local();
                $tempKey = '_tmp/dav_' . bin2hex(random_bytes(8));
                $local->putRange($tempKey, 0, $body);
                $local->move($tempKey, $storageKey);
                $asets = $storageKey;
            }
            $written = true;
        } catch (\Throwable $e) {
            Logger::error('dav store failed: ' . $e->getMessage());
            return ['ok' => false, 'status' => 507, 'message' => '存储写入失败', 'created' => false];
        }

        $oldRecord = $existing !== null ? (string)($existing['asets'] ?? '') : '';
        $oldBytes = 0;
        if ($existing !== null) {
            $oldBytes = StorageManager::sizeOfRecord($oldRecord);
            if ($oldBytes === null) {
                $oldBytes = (int)round((float)($existing['sizes'] ?? 0) * 1024 * 1024);
            }
        }
        try {
            $created = Database::transaction(function () use ($uid, $dirId, $name, $existing, $fileId, $asets, $bytes, $oldBytes) {
                $pdo = Database::pdo();
                $userRepo = new UserRepository();
                $user = $userRepo->findByIdForUpdate($pdo, $uid);
                if ($user === null) {
                    throw new \RuntimeException('user not found');
                }
                $capacity = (float)($user['capacity'] ?? 0);
                $used = (float)($user['capacityed'] ?? 0);
                $limit = QuotaService::vipActive($user) ? $capacity * 1.5 : $capacity;
                $deltaGb = ($bytes - $oldBytes) / (1024 * 1024 * 1024);
                if ($used + $deltaGb > $limit + 1e-9) {
                    throw new \RuntimeException('not enough space');
                }
                $sizeMb = round($bytes / (1024 * 1024), 6);
                $time = date('Y-m-d H:i:s');
                if ($existing !== null) {
                    $fileRepo = new FileRepository();
                    $locked = $fileRepo->findOwnedForUpdate($pdo, $uid, $fileId);
                    if ($locked === null) {
                        throw new \RuntimeException('file vanished');
                    }
                    if (!$fileRepo->updateContent($uid, $fileId, $name, $dirId, $asets, $sizeMb, $time)) {
                        throw new \RuntimeException('update failed');
                    }
                } else {
                    (new FileRepository())->insert([
                        'id' => $fileId,
                        'names' => $name,
                        'pwd' => 'null',
                        'froms' => $uid,
                        'timei' => $time,
                        'asets' => $asets,
                        'numd' => -1,
                        'isdic' => $dirId,
                        'sizes' => $sizeMb,
                        'tags' => '',
                    ]);
                }
                $userRepo->addCapacityUsed($uid, $deltaGb);
                return $existing === null;
            });
        } catch (\Throwable $e) {
            if ($written) {
                StorageManager::deleteRecord($asets);
            }
            $quota = str_contains($e->getMessage(), 'not enough space');
            return ['ok' => false, 'status' => $quota ? 507 : 500, 'message' => $quota ? '存储空间不足' : '写入失败', 'created' => false];
        }
        if ($oldRecord !== '' && $oldRecord !== $asets) {
            StorageManager::deleteRecord($oldRecord);
        }
        AuditService::record($created ? 'dav_put_create' : 'dav_put_overwrite', 'file', $fileId, $uid, 'name=' . $name . ' size=' . $bytes);
        return ['ok' => true, 'status' => $created ? 201 : 204, 'message' => 'ok', 'created' => $created, 'fileId' => $fileId];
    }

    private static function handleDelete(string $uid, array $segments): array
    {
        if (!$segments) {
            return self::response(405, self::davHeaders(), 'Method Not Allowed');
        }
        $target = self::resolve($uid, $segments);
        if ($target['type'] === 'missing') {
            return self::response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
        }
        if ($target['type'] === 'dir') {
            $res = FileService::deleteDirectory($uid, $target['id']);
        } else {
            $res = FileService::deleteFile($uid, Crypto::encodeId($target['id']));
        }
        return self::response($res['success'] ? 204 : 500, self::davHeaders(), $res['success'] ? '' : 'Delete Failed');
    }

    private static function handleMkcol(string $uid, array $segments, string $body): array
    {
        if (trim($body) !== '') {
            return self::response(415, ['Content-Type' => 'text/plain; charset=utf-8'], 'MKCOL body not supported');
        }
        $parent = self::resolveParent($uid, $segments);
        if (!$parent['ok']) {
            return self::response($parent['status'], self::davHeaders(), $parent['status'] === 409 ? 'Conflict' : 'Method Not Allowed');
        }
        $target = self::resolve($uid, $segments);
        if ($target['type'] !== 'missing') {
            return self::response(405, self::davHeaders(), 'Method Not Allowed');
        }
        $res = FileService::createDirectory($uid, $parent['name'], $parent['parentId']);
        if (!$res['success']) {
            return self::response(409, ['Content-Type' => 'text/plain; charset=utf-8'], $res['message']);
        }
        return self::response(201, self::davHeaders(), '');
    }

    private static function handleCopyMove(string $uid, array $segments, array $headers, bool $isMove): array
    {
        if (!$segments) {
            return self::response(405, self::davHeaders(), 'Method Not Allowed');
        }
        $source = self::resolve($uid, $segments);
        if ($source['type'] === 'missing') {
            return self::response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
        }
        $destination = trim((string)($headers['destination'] ?? ''));
        if ($destination === '') {
            return self::response(400, ['Content-Type' => 'text/plain; charset=utf-8'], 'Missing Destination header');
        }
        $destPath = parse_url($destination, PHP_URL_PATH);
        if (!is_string($destPath) || $destPath === '') {
            return self::response(400, ['Content-Type' => 'text/plain; charset=utf-8'], 'Invalid Destination');
        }
        $parsedDest = self::parsePath($destPath);
        if (!$parsedDest['ok'] || empty($parsedDest['segments'])) {
            return self::response(400, ['Content-Type' => 'text/plain; charset=utf-8'], 'Invalid Destination path');
        }
        $destSegments = $parsedDest['segments'];
        $parent = self::resolveParent($uid, $destSegments);
        if (!$parent['ok']) {
            return self::response($parent['status'], self::davHeaders(), $parent['status'] === 409 ? 'Conflict' : 'Method Not Allowed');
        }
        $overwrite = strtoupper(trim((string)($headers['overwrite'] ?? 'T'))) !== 'F';
        $existingDest = self::resolve($uid, $destSegments);
        $destExisted = $existingDest['type'] !== 'missing';
        if ($destExisted && !$overwrite) {
            return self::response(412, self::davHeaders(), 'Precondition Failed');
        }
        $samePath = $source['type'] === $existingDest['type'] && $source['id'] === $existingDest['id'];

        // 目录移动/复制到自身子树内必须拒绝
        $dirRepo = new DirectoryRepository();
        if ($source['type'] === 'dir' && $dirRepo->isDescendantOf(Database::pdo(), $uid, $parent['parentId'], $source['id'])) {
            return self::response(403, ['Content-Type' => 'text/plain; charset=utf-8'], '不能移动到自身子目录');
        }
        if ($source['type'] === 'dir' && $parent['parentId'] === $source['id']) {
            return self::response(403, ['Content-Type' => 'text/plain; charset=utf-8'], '不能移动到自身子目录');
        }

        if ($destExisted && !$samePath) {
            if ($existingDest['type'] === 'dir') {
                FileService::deleteDirectory($uid, $existingDest['id']);
            } else {
                FileService::deleteFile($uid, Crypto::encodeId($existingDest['id']));
            }
        }
        if ($samePath && $isMove) {
            return self::response(204, self::davHeaders(), '');
        }

        if ($isMove) {
            if ($source['type'] === 'file') {
                $fileRepo = new FileRepository();
                if (!$fileRepo->renameAndMove($uid, $source['id'], $parent['name'], $parent['parentId'])) {
                    return self::response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Move failed');
                }
            } else {
                $dirRepo->rename($uid, $source['id'], $parent['name']);
                $dirRepo->move($uid, $source['id'], $parent['parentId']);
                if ($dirRepo->findOwned($uid, $source['id']) === null) {
                    return self::response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Move failed');
                }
            }
            AuditService::record('dav_move', 'dav', $source['id'], $uid, 'to=' . implode('/', $destSegments));
            return self::response($destExisted ? 204 : 201, self::davHeaders(), '');
        }

        // COPY
        if ($source['type'] === 'file') {
            $row = $source['row'] ?? [];
            $target = StorageManager::forRecord((string)$row['asets']);
            $size = StorageManager::sizeOfRecord((string)$row['asets']);
            if ($size === null) {
                return self::response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Source content not found');
            }
            if ($size > self::MAX_COPY_BYTES) {
                return self::response(413, ['Content-Type' => 'text/plain; charset=utf-8'], '文件超过复制上限');
            }
            $data = StorageManager::readBytes((string)$row['asets'], 0, $size);
            if (!is_string($data)) {
                return self::response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Read failed');
            }
            $res = self::storeContent($uid, $parent['parentId'], $parent['name'], $data, null);
            if (!$res['ok']) {
                return self::response($res['status'], ['Content-Type' => 'text/plain; charset=utf-8'], $res['message']);
            }
            AuditService::record('dav_copy', 'dav', $source['id'], $uid, 'to=' . implode('/', $destSegments));
            return self::response($destExisted ? 204 : 201, self::davHeaders(), '');
        }

        $copy = self::copyDirectoryTree($uid, $source['id'], $parent['parentId'], $parent['name'], (string)($source['row']['icon'] ?? ''));
        if (!$copy['ok']) {
            return self::response($copy['status'], ['Content-Type' => 'text/plain; charset=utf-8'], $copy['message']);
        }
        AuditService::record('dav_copy', 'dav', $source['id'], $uid, 'to=' . implode('/', $destSegments) . ' files=' . $copy['files']);
        return self::response($destExisted ? 204 : 201, self::davHeaders(), '');
    }

    /** @return array{ok:bool,status:int,message:string,files:int} */
    private static function copyDirectoryTree(string $uid, string $sourceDirId, string $destParentId, string $destName, string $icon): array
    {
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();
        $sourceRows = $dirRepo->findOwnedByIdsIncludingDeleted(Database::pdo(), $uid, [$sourceDirId]);
        if (!$sourceRows || !empty($sourceRows[0]['deleted_at'])) {
            return ['ok' => false, 'status' => 404, 'message' => 'Source directory missing', 'files' => 0];
        }
        $allDirIds = $dirRepo->collectDescendantIds(Database::pdo(), $uid, $sourceDirId);
        $rows = $dirRepo->findOwnedByIdsIncludingDeleted(Database::pdo(), $uid, $allDirIds);
        $dirMap = []; // old id => [row, new id, new parent id]
        $newRootId = FileService::generateDirectoryId($dirRepo);
        $dirMap[$sourceDirId] = ['name' => $destName, 'icon' => $icon, 'parent' => $destParentId, 'newId' => $newRootId, 'timei' => date('Y-m-d H:i:s')];
        // BFS 保证父目录先映射
        $queue = [$sourceDirId];
        $byParent = [];
        foreach ($rows as $row) {
            if ((string)$row['id'] === $sourceDirId) {
                continue;
            }
            $byParent[(string)$row['dicfrom']][] = $row;
        }
        while ($queue) {
            $current = array_shift($queue);
            foreach ($byParent[$current] ?? [] as $row) {
                $newId = FileService::generateDirectoryId($dirRepo);
                $dirMap[(string)$row['id']] = [
                    'name' => (string)$row['names'],
                    'icon' => (string)($row['icon'] ?? ''),
                    'parent' => $dirMap[$current]['newId'],
                    'newId' => $newId,
                    'timei' => date('Y-m-d H:i:s'),
                ];
                $queue[] = (string)$row['id'];
            }
        }
        $files = [];
        foreach ($dirMap as $oldId => $meta) {
            $list = $fileRepo->listByOwnerAndDir($uid, $oldId);
            foreach ($list as $f) {
                $files[] = ['row' => $f, 'newDir' => $meta['newId']];
            }
        }
        if (count($files) > 200) {
            return ['ok' => false, 'status' => 507, 'message' => '目录文件过多，无法复制', 'files' => 0];
        }
        $totalBytes = 0;
        $payloads = [];
        foreach ($files as $item) {
            $size = StorageManager::sizeOfRecord((string)$item['row']['asets']);
            if ($size === null) {
                continue;
            }
            $totalBytes += $size;
            if ($totalBytes > self::maxBytes()) {
                return ['ok' => false, 'status' => 507, 'message' => '复制总大小超过 ' . intdiv(self::maxBytes(), 1048576) . ' MB 限制', 'files' => 0];
            }
            $data = StorageManager::readBytes((string)$item['row']['asets'], 0, $size);
            if (!is_string($data)) {
                return ['ok' => false, 'status' => 500, 'message' => '读取源文件失败', 'files' => 0];
            }
            $payloads[] = ['row' => $item['row'], 'newDir' => $item['newDir'], 'data' => $data];
        }
        $storedRecords = [];
        $newFileIds = [];
        try {
            // 先写入存储对象
            foreach ($payloads as $i => $item) {
                $bytes = strlen($item['data']);
                $driver = StorageManager::forUpload($bytes);
                $fileId = UploadService::generateFileId();
                $name = (string)$item['row']['names'];
                $key = $driver['name'] === 's3' ? $fileId . '_' . $name : $uid . '/' . $fileId . '_' . $name;
                if ($driver['name'] === 's3') {
                    $storage = StorageManager::s3();
                    $uploadId = $storage->beginMultipart($key);
                    $part = $storage->uploadPart($key, $uploadId, 1, $item['data']);
                    $storage->completeMultipart($key, $uploadId, [$part]);
                    $asets = 's3::>' . $key;
                } else {
                    $local = StorageManager::local();
                    $tempKey = '_tmp/davcopy_' . bin2hex(random_bytes(8));
                    $local->putRange($tempKey, 0, $item['data']);
                    $local->move($tempKey, $key);
                    $asets = $key;
                }
                $storedRecords[] = $asets;
                $payloads[$i]['asets'] = $asets;
                $payloads[$i]['fileId'] = $fileId;
                $newFileIds[] = $fileId;
            }
            Database::transaction(function () use ($uid, $dirMap, $payloads) {
                $pdo = Database::pdo();
                $userRepo = new UserRepository();
                $user = $userRepo->findByIdForUpdate($pdo, $uid);
                if ($user === null) {
                    throw new \RuntimeException('user not found');
                }
                $capacity = (float)($user['capacity'] ?? 0);
                $used = (float)($user['capacityed'] ?? 0);
                $limit = QuotaService::vipActive($user) ? $capacity * 1.5 : $capacity;
                $totalBytes = 0;
                foreach ($payloads as $item) {
                    $totalBytes += strlen($item['data']);
                }
                $totalGb = $totalBytes / (1024 * 1024 * 1024);
                if ($used + $totalGb > $limit + 1e-9) {
                    throw new \RuntimeException('not enough space');
                }
                foreach ($dirMap as $meta) {
                    (new DirectoryRepository())->insert([
                        'id' => $meta['newId'],
                        'names' => $meta['name'],
                        'timei' => $meta['timei'],
                        'froms' => $uid,
                        'dicfrom' => $meta['parent'],
                        'icon' => $meta['icon'],
                    ]);
                }
                $fileRepo = new FileRepository();
                foreach ($payloads as $item) {
                    $bytes = strlen($item['data']);
                    $fileRepo->insert([
                        'id' => $item['fileId'],
                        'names' => (string)$item['row']['names'],
                        'pwd' => (string)($item['row']['pwd'] ?? 'null'),
                        'froms' => $uid,
                        'timei' => date('Y-m-d H:i:s'),
                        'asets' => $item['asets'],
                        'numd' => -1,
                        'isdic' => $item['newDir'],
                        'sizes' => round($bytes / (1024 * 1024), 6),
                        'tags' => (string)($item['row']['tags'] ?? ''),
                    ]);
                }
                if ($totalGb > 0) {
                    $userRepo->addCapacityUsed($uid, $totalGb);
                }
            });
        } catch (\Throwable $e) {
            foreach ($storedRecords as $record) {
                StorageManager::deleteRecord($record);
            }
            $quota = str_contains($e->getMessage(), 'not enough space');
            Logger::error('dav copy dir failed: ' . $e->getMessage());
            return ['ok' => false, 'status' => $quota ? 507 : 500, 'message' => $quota ? '存储空间不足' : '复制目录失败', 'files' => 0];
        }
        return ['ok' => true, 'status' => 201, 'message' => 'ok', 'files' => count($payloads)];
    }

    private static function handleLock(array $segments): array
    {
        $token = 'opaquelocktoken:' . sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $href = self::href($segments, true);
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<D:prop xmlns:D="DAV:"><D:lockdiscovery><D:activelock>'
            . '<D:locktype><D:write/></D:locktype><D:lockscope><D:exclusive/></D:lockscope><D:depth>infinity</D:depth>'
            . '<D:owner>cloudsumion</D:owner><D:timeout>Second-3600</D:timeout>'
            . '<D:locktoken><D:href>' . self::x($token) . '</D:href></D:locktoken>'
            . '<D:lockroot><D:href>' . self::x($href) . '</D:href></D:lockroot>'
            . '</D:activelock></D:lockdiscovery></D:prop>';
        return self::response(200, self::davHeaders(['Lock-Token' => '<' . $token . '>', 'Content-Type' => 'application/xml; charset=utf-8']), $xml);
    }

    private static function propfindEntry(string $href, string $name, string $type, ?array $row): string
    {
        $isDir = $type === 'dir';
        $modified = $row !== null && !empty($row['timei']) ? (strtotime((string)$row['timei']) ?: time()) : time();
        $props = '<D:displayname>' . self::x($name === 'dav' ? 'dav' : $name) . '</D:displayname>'
            . '<D:getlastmodified>' . gmdate('D, d M Y H:i:s', $modified) . ' GMT</D:getlastmodified>';
        if ($isDir) {
            $props .= '<D:resourcetype><D:collection/></D:resourcetype>';
            $props .= '<D:getetag>"dir-' . self::x((string)($row['id'] ?? 'root')) . '-' . $modified . '"</D:getetag>';
        } else {
            $size = 0;
            if ($row !== null) {
                $size = StorageManager::sizeOfRecord((string)$row['asets']) ?? (int)round((float)($row['sizes'] ?? 0) * 1024 * 1024);
            }
            $props .= '<D:resourcetype/>'
                . '<D:getcontentlength>' . $size . '</D:getcontentlength>'
                . '<D:getcontenttype>application/octet-stream</D:getcontenttype>'
                . '<D:getetag>"' . self::x((string)($row['id'] ?? '')) . '-' . $size . '-' . $modified . '"</D:getetag>';
        }
        return '<D:response><D:href>' . self::x($href) . '</D:href>'
            . '<D:propstat><D:prop>' . $props . '</D:prop><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response>';
    }

    private static function href(array $segments, bool $isDir): string
    {
        if (!$segments) {
            return '/dav/';
        }
        $path = '/dav/' . implode('/', array_map('rawurlencode', $segments));
        return $isDir ? $path . '/' : $path;
    }

    private static function childHref(array $parentSegments, string $childName, bool $isDir): string
    {
        $segments = array_merge($parentSegments, [$childName]);
        return self::href($segments, $isDir);
    }

    private static function xmlError(string $message): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><D:error xmlns:D="DAV:"><D:message>' . self::x($message) . '</D:message></D:error>';
    }

    private static function x(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @return array<string,string> */
    private static function davHeaders(array $extra = []): array
    {
        return array_merge([
            'DAV' => '1, 2',
            'MS-Author-Via' => 'DAV',
            'X-Content-Type-Options' => 'nosniff',
        ], $extra);
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,stream?:array{storage:StorageInterface,key:string}}
     */
    private static function response(int $status, array $headers = [], string $body = ''): array
    {
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }
}

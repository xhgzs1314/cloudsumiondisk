<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\UserRepository;
use App\Storage\StorageManager;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Logger;
use App\Support\RedisClient;
use App\Support\Validator;

/**
 * 分片上传服务（P2 A-06/A-07 + 第五轮双平面传输）
 *
 * 代理上传：沿用 5MB 分片协议，但会话改为 Redis Lua 原子状态机，支持同一文件任意分片乱序/并发。
 * 直传上传（新）：POST /upload/init 仅做鉴权/配额预占/安全校验并签发短时 UploadPart URL，
 * 数据由客户端直传 S3；POST /upload/complete 以 S3 ListParts 为权威校验后原子落库。
 */
final class UploadService
{
    /** 默认 100MB；实际生效值由后台「上传限制」配置决定。 */
    public const MAX_FILE_SIZE = 104857600; // 100MB
    public const DIRECT_PART_SIZE = 5242880; // 5MB

    /** 当前生效的单文件上传上限（字节），后台可配，失败时回退默认 100MB。 */
    public static function maxUploadBytes(): int
    {
        try {
            return \App\Services\SettingsService::upload()['max_mb'] * 1048576;
        } catch (\Throwable $e) {
            return self::MAX_FILE_SIZE;
        }
    }

    private const DENIED_EXT = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'htaccess', 'htpasswd',
        'asp', 'aspx', 'jsp', 'jspx', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'bat', 'cmd', 'com', 'msi', 'dll', 'so',
    ];

    private const DENIED_MIME_PATTERNS = [
        'text/x-php', 'application/x-php', 'application/x-httpd-php',
        'application/x-dosexec', 'application/x-msdownload', 'application/x-msdos-program',
        'application/x-executable', 'application/x-sharedlib', 'application/x-mach-binary',
        'application/x-sh', 'text/x-shellscript', 'application/x-csh',
    ];

    /**
     * 校验上传 token 头。
     * @param array<string,string> $headers 小写 header 名 => 值
     * @return array{ok:bool,message?:string,uid?:string,is_visitor?:bool}
     */
    private static function resolveUploader(array $headers): array
    {
        $tokenCipher = trim((string)($headers['x-file-token-s'] ?? ''));
        $uidHeader = trim((string)($headers['x-file-token-e'] ?? ''));
        if ($tokenCipher === '') {
            return ['ok' => false, 'message' => 'invalid token'];
        }
        $tokenPlain = Crypto::decryptWithKeyRing($tokenCipher);
        if ($tokenPlain === '') {
            return ['ok' => false, 'message' => 'invalid token'];
        }
        $isVisitor = $uidHeader === 'visitor';
        if ($isVisitor) {
            $uid = 'visitor';
        } else {
            $payload = AuthService::tokenPayload($tokenPlain);
            $boundUid = is_array($payload) && !empty($payload['user_id']) ? (string)$payload['user_id'] : '';
            if ($boundUid === '' || !hash_equals($boundUid, $uidHeader)) {
                return ['ok' => false, 'message' => 'identity mismatch'];
            }
            $uid = $boundUid;
        }
        if ($uid !== 'visitor' && !Validator::uid($uid)) {
            return ['ok' => false, 'message' => 'invalid user id'];
        }
        return ['ok' => true, 'uid' => $uid, 'is_visitor' => $isVisitor];
    }

    /**
     * 代理分片上传入口（POST /upload/）。
     * @param array<string,mixed> $server
     * @param array<string,string> $headers 小写 header 名 => 值
     */
    public static function handle(array $server, array $headers, string $body): array
    {
        $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            return ['success' => false, 'message' => 'error: requests are not allowed'];
        }
        $auth = self::resolveUploader($headers);
        if (!$auth['ok']) {
            return ['success' => false, 'message' => (string)($auth['message'] ?? 'invalid token')];
        }
        $uid = (string)$auth['uid'];
        $isVisitor = (bool)$auth['is_visitor'];
        $password = (string)($headers['x-file-password'] ?? 'null');
        $chunkIndex = (int)($headers['x-file-chunkindex'] ?? 0);
        $uploadKey = urldecode((string)($headers['x-file-uploadid'] ?? ''));
        $dicFolder = trim(urldecode((string)($headers['x-file-dicid'] ?? '/')));
        if ($dicFolder === '') {
            $dicFolder = '/';
        }
        $fileName = Validator::fileNameNormalize(urldecode((string)($headers['x-file-name'] ?? '')));
        $fileType = urldecode((string)($headers['x-file-type'] ?? ''));
        $contentRange = (string)($server['HTTP_CONTENT_RANGE'] ?? '');

        if (!Validator::fileName($fileName)) {
            return ['success' => false, 'message' => 'invalid file name'];
        }
        if (!self::extensionAllowed($fileName)) {
            return ['success' => false, 'message' => 'file type not allowed'];
        }
        if ($uploadKey === '' || mb_strlen($uploadKey) > 200) {
            return ['success' => false, 'message' => 'error: upload id not found'];
        }
        if ($chunkIndex < 1 || $chunkIndex > 10000) {
            return ['success' => false, 'message' => 'error: invalid chunk index'];
        }
        if (!preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $contentRange, $m)) {
            return ['success' => false, 'message' => 'error: invalid Content-Range header'];
        }
        $startByte = (int)$m[1];
        $endByte = (int)$m[2];
        $totalSize = (int)$m[3];
        if ($totalSize <= 0 || $totalSize > self::maxUploadBytes() || $startByte < 0 || $endByte < $startByte || $endByte >= $totalSize) {
            return ['success' => false, 'message' => 'file size is too large'];
        }
        if (strlen($body) !== ($endByte - $startByte + 1)) {
            return ['success' => false, 'message' => 'error: chunk size mismatch'];
        }

        $settings = \App\Support\Settings::get('website_array', []);
        if ($isVisitor && $totalSize > (int)($settings['notlogined2'] ?? 5) * 1024 * 1024) {
            return ['success' => false, 'message' => 'file size is too large'];
        }

        $redis = RedisClient::connection();
        $session = UploadSessionStore::get($redis, $uploadKey);
        if ($session !== null) {
            if (($session['uid'] ?? '') !== $uid || ($session['name'] ?? '') !== $fileName || (int)($session['total'] ?? 0) !== $totalSize) {
                return ['success' => false, 'message' => 'error: upload session mismatch'];
            }
            if (($session['mode'] ?? 'proxy') === 'direct') {
                return ['success' => false, 'message' => 'error: upload mode mismatch'];
            }
        } else {
            // 任意分片都可触发会话初始化；用每上传锁避免并发初始化多次 beginMultipart/重复预占
            $lockToken = bin2hex(random_bytes(8));
            $locked = false;
            for ($i = 0; $i < 50; $i++) {
                if (UploadSessionStore::acquireInitLock($redis, $uploadKey, $lockToken)) {
                    $locked = true;
                    break;
                }
                $session = UploadSessionStore::get($redis, $uploadKey);
                if ($session !== null) {
                    break;
                }
                usleep(60000);
            }
            if ($session === null) {
                if (!$locked) {
                    return ['success' => false, 'message' => 'error: upload id not found'];
                }
                try {
                    $session = UploadSessionStore::get($redis, $uploadKey);
                    if ($session === null) {
                        $created = self::createSession([
                            'uid' => $uid,
                            'is_visitor' => $isVisitor,
                            'upload_key' => $uploadKey,
                            'name' => $fileName,
                            'type' => $fileType,
                            'pwd' => $password,
                            'dic' => $dicFolder,
                            'total' => $totalSize,
                            'mode' => 'proxy',
                            'part_size' => self::DIRECT_PART_SIZE,
                            'hide_in_space' => (string)($headers['x-file-hide-in-space'] ?? '0'),
                        ]);
                        if (!$created['ok']) {
                            return ['success' => false, 'message' => (string)$created['message']];
                        }
                        $session = $created['session'];
                    }
                } finally {
                    UploadSessionStore::releaseInitLock($redis, $uploadKey, $lockToken);
                }
            }
            if ($session !== null && (($session['uid'] ?? '') !== $uid || ($session['name'] ?? '') !== $fileName || (int)($session['total'] ?? 0) !== $totalSize)) {
                return ['success' => false, 'message' => 'error: upload session mismatch'];
            }
        }

        if ($startByte === 0) {
            try {
                self::assertSafeContent($body, $fileName);
            } catch (\Throwable $e) {
                Logger::warning('upload content rejected', ['name' => $fileName, 'reason' => $e->getMessage()]);
                self::abortSession($session);
                return ['success' => false, 'message' => 'error: failed to upload file'];
            }
        }

        $driverName = (string)$session['driver'];
        $storageKey = (string)$session['storage_key'];
        $tempKey = (string)$session['temp_key'];

        try {
            if ($driverName === 's3') {
                $storage = StorageManager::s3();
                $multipartId = (string)($session['multipart_id'] ?? '');
                if ($multipartId === '') {
                    throw new \RuntimeException('upload id not found');
                }
                $part = $storage->uploadPart($storageKey, $multipartId, $chunkIndex, $body);
                $etag = (string)($part['ETag'] ?? '');
            } else {
                StorageManager::local()->putRange($tempKey, $startByte, $body);
                $etag = '';
            }
        } catch (\Throwable $e) {
            Logger::error('upload chunk failed: ' . $e->getMessage(), ['upload' => $uploadKey, 'chunk' => $chunkIndex]);
            return ['success' => false, 'message' => 'error: failed to upload file'];
        }

        $registered = UploadSessionStore::registerPart(
            $redis,
            $uploadKey,
            $chunkIndex,
            $startByte,
            $endByte,
            $etag,
            strlen($body)
        );
        $status = (string)$registered['status'];
        if (!in_array($status, ['ok', 'claimed', 'in_progress', 'duplicate'], true)) {
            $messages = [
                'missing' => 'error: upload id not found',
                'overlap' => 'error: chunk range overlap',
                'conflict' => 'error: upload session mismatch',
                'invalid' => 'error: invalid chunk range',
            ];
            return ['success' => false, 'message' => $messages[$status] ?? 'error: failed to upload file'];
        }
        $updatedSession = is_array($registered['session']) ? $registered['session'] : $session;
        if ($status === 'claimed') {
            return self::finalizeClaimed($updatedSession, $uploadKey);
        }
        if (($endByte + 1) >= $totalSize && $status === 'in_progress') {
            return ['success' => true, 'message' => 'chunk uploaded, finalizing'];
        }
        return ['success' => true, 'message' => 'chunk uploaded successfully'];
    }

    /**
     * 初始化并持久化上传会话（代理上传 / 直传共用）。
     * @param array<string,mixed> $args
     * @return array{ok:bool,message?:string,mode?:string,session?:array<string,mixed>}
     */
    private static function createSession(array $args): array
    {
        $uid = (string)$args['uid'];
        $isVisitor = (bool)$args['is_visitor'];
        $uploadKey = (string)$args['upload_key'];
        $fileName = (string)$args['name'];
        $totalSize = (int)$args['total'];
        $mode = (string)($args['mode'] ?? 'proxy');
        $dicFolder = (string)$args['dic'];
        $pwd = trim((string)$args['pwd']);
        if ($pwd === '') {
            $pwd = 'null';
        }

        if (!$isVisitor && !QuotaService::reserveUpload($uid, $uploadKey, $totalSize)) {
            return ['ok' => false, 'message' => 'error: not enough space'];
        }
        if (!$isVisitor && !(new DirectoryRepository())->isOwnedOrRoot($uid, $dicFolder)) {
            QuotaService::releaseUpload($uid, $uploadKey);
            return ['ok' => false, 'message' => 'error: directory not found'];
        }
        $driver = StorageManager::forUpload($totalSize);
        if ($mode === 'direct' && $driver['name'] !== 's3') {
            QuotaService::releaseUpload($uid, $uploadKey);
            return ['ok' => false, 'mode' => 'proxy', 'message' => 'direct upload unavailable'];
        }
        $fileid = self::generateFileId();
        $storageKey = $driver['name'] === 's3'
            ? $fileid . '_' . $fileName
            : $uid . '/' . $fileid . '_' . $fileName;
        $tempKey = '_tmp/' . sha1($uploadKey) . '/' . $fileName;
        $multipartId = '';
        if ($driver['name'] === 's3') {
            try {
                $multipartId = StorageManager::s3()->beginMultipart($storageKey);
            } catch (\Throwable $e) {
                Logger::error('upload init multipart failed: ' . $e->getMessage(), ['upload' => $uploadKey]);
                QuotaService::releaseUpload($uid, $uploadKey);
                return ['ok' => false, 'message' => 'error: failed to upload file'];
            }
        }
        $session = [
            'upload_key' => $uploadKey,
            'uid' => $uid,
            'fileid' => $fileid,
            'name' => $fileName,
            'type' => (string)($args['type'] ?? ''),
            'pwd' => $pwd,
            'dic' => $dicFolder,
            'total' => $totalSize,
            'driver' => $driver['name'],
            'storage_key' => $storageKey,
            'temp_key' => $tempKey,
            'multipart_id' => $multipartId,
            'mode' => $mode,
            'part_size' => (int)($args['part_size'] ?? self::DIRECT_PART_SIZE),
            'hide_in_space' => ((string)($args['hide_in_space'] ?? '0')) === '1' ? 1 : 0,
            'state' => 'active',
            'parts' => [],
            'created_at' => time(),
        ];
        $redis = RedisClient::connection();
        if (!UploadSessionStore::put($redis, $session)) {
            if ($driver['name'] === 's3' && $multipartId !== '') {
                try {
                    StorageManager::s3()->abortMultipart($storageKey, $multipartId);
                } catch (\Throwable $ignore) {
                }
            }
            QuotaService::releaseUpload($uid, $uploadKey);
            return ['ok' => false, 'message' => 'error: failed to upload file'];
        }
        return ['ok' => true, 'session' => $session];
    }

    /**
     * 直传初始化（POST /upload/init）：只做控制面，返回分片预签名 PUT URL。
     * 仅当目标存储为 S3 时可用；本地存储返回 mode=proxy 由客户端回退代理分片。
     * @param array<string,string> $headers
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function initDirect(array $headers, array $payload): array
    {
        $auth = self::resolveUploader($headers);
        if (!$auth['ok']) {
            return ['success' => false, 'message' => (string)($auth['message'] ?? 'invalid token')];
        }
        $uid = (string)$auth['uid'];
        $isVisitor = (bool)$auth['is_visitor'];
        $fileName = Validator::fileNameNormalize(trim((string)($payload['name'] ?? '')));
        if (!Validator::fileName($fileName)) {
            return ['success' => false, 'message' => 'invalid file name'];
        }
        if (!self::extensionAllowed($fileName)) {
            return ['success' => false, 'message' => 'file type not allowed'];
        }
        $totalSize = (int)($payload['size'] ?? 0);
        if ($totalSize <= 0 || $totalSize > self::maxUploadBytes()) {
            return ['success' => false, 'message' => 'file size is too large'];
        }
        $settings = \App\Support\Settings::get('website_array', []);
        if ($isVisitor && $totalSize > (int)($settings['notlogined2'] ?? 5) * 1024 * 1024) {
            return ['success' => false, 'message' => 'file size is too large'];
        }
        $dicFolder = trim((string)($payload['dic'] ?? '/'));
        if ($dicFolder === '') {
            $dicFolder = '/';
        }
        $driver = StorageManager::forUpload($totalSize);
        if ($driver['name'] !== 's3') {
            return ['success' => false, 'mode' => 'proxy', 'message' => 'direct upload unavailable'];
        }
        $uploadKey = 'd' . bin2hex(random_bytes(12));
        $created = self::createSession([
            'uid' => $uid,
            'is_visitor' => $isVisitor,
            'upload_key' => $uploadKey,
            'name' => $fileName,
            'type' => (string)($payload['type'] ?? 'application/octet-stream'),
            'pwd' => (string)($payload['pwd'] ?? 'null'),
            'dic' => $dicFolder,
            'total' => $totalSize,
            'mode' => 'direct',
            'part_size' => self::DIRECT_PART_SIZE,
            'hide_in_space' => (string)($payload['hide_in_space'] ?? '0'),
        ]);
        if (!$created['ok']) {
            $out = ['success' => false, 'message' => (string)$created['message']];
            if (isset($created['mode'])) {
                $out['mode'] = $created['mode'];
            }
            return $out;
        }
        $session = $created['session'];
        $storageKey = (string)$session['storage_key'];
        $multipartId = (string)$session['multipart_id'];
        $partSize = (int)$session['part_size'];
        $totalParts = (int)ceil($totalSize / $partSize);
        try {
            $s3 = StorageManager::s3();
            $parts = [];
            for ($i = 1; $i <= $totalParts; $i++) {
                $start = ($i - 1) * $partSize;
                $end = min($totalSize - 1, $start + $partSize - 1);
                $parts[] = [
                    'part_number' => $i,
                    'start' => $start,
                    'end' => $end,
                    'size' => $end - $start + 1,
                    'url' => $s3->presignedUploadPartUrl($storageKey, $multipartId, $i, 3600),
                ];
            }
        } catch (\Throwable $e) {
            Logger::error('direct init presign failed: ' . $e->getMessage());
            self::abortSession($session);
            return ['success' => false, 'message' => 'error: failed to upload file'];
        }
        return [
            'success' => true,
            'mode' => 'direct-s3',
            'upload_id' => $uploadKey,
            'part_size' => $partSize,
            'total_parts' => $totalParts,
            'total_size' => $totalSize,
            'parts' => $parts,
            'expires_in' => 3600,
        ];
    }

    /**
     * 直传完成（POST /upload/complete）：以 S3 ListParts 为权威校验分片后完成并落库。
     * payload: { upload_id: string, abort?: bool }
     * @param array<string,string> $headers
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function completeDirect(array $headers, array $payload): array
    {
        $auth = self::resolveUploader($headers);
        if (!$auth['ok']) {
            return ['success' => false, 'message' => (string)($auth['message'] ?? 'invalid token')];
        }
        $uid = (string)$auth['uid'];
        $uploadKey = trim((string)($payload['upload_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $uploadKey)) {
            return ['success' => false, 'message' => 'error: upload id not found'];
        }
        $redis = RedisClient::connection();
        $session = UploadSessionStore::get($redis, $uploadKey);
        if ($session === null) {
            return ['success' => false, 'message' => 'error: upload id not found'];
        }
        if (($session['mode'] ?? '') !== 'direct') {
            return ['success' => false, 'message' => 'error: upload mode mismatch'];
        }
        if (($session['uid'] ?? '') !== $uid) {
            return ['success' => false, 'message' => 'identity mismatch'];
        }
        if (!empty($payload['abort'])) {
            self::abortSession($session);
            return ['success' => true, 'message' => 'upload aborted'];
        }
        $claim = UploadSessionStore::claimDirect($redis, $uploadKey, $uid);
        $status = (string)$claim['status'];
        if ($status === 'in_progress' || $status === 'done') {
            return ['success' => false, 'message' => 'error: upload finalizing, retry later'];
        }
        if ($status === 'identity') {
            return ['success' => false, 'message' => 'identity mismatch'];
        }
        if ($status === 'mode') {
            return ['success' => false, 'message' => 'error: upload mode mismatch'];
        }
        if ($status !== 'claimed' || !is_array($claim['session'])) {
            return ['success' => false, 'message' => 'error: upload id not found'];
        }
        $session = $claim['session'];
        $storageKey = (string)$session['storage_key'];
        $multipartId = (string)$session['multipart_id'];
        $totalSize = (int)$session['total'];
        $partSize = (int)($session['part_size'] ?? self::DIRECT_PART_SIZE);
        $totalParts = (int)ceil($totalSize / $partSize);

        try {
            $s3 = StorageManager::s3();
            $listed = $s3->listParts($storageKey, $multipartId);
        } catch (\Throwable $e) {
            Logger::error('direct complete listParts failed: ' . $e->getMessage());
            self::abortSession($session);
            return ['success' => false, 'message' => 'error: unable to complete multipart upload'];
        }
        $byNumber = [];
        foreach ($listed as $part) {
            $byNumber[(int)$part['PartNumber']] = $part;
        }
        $missing = [];
        $mismatched = [];
        $completeParts = [];
        for ($i = 1; $i <= $totalParts; $i++) {
            $expectedStart = ($i - 1) * $partSize;
            $expectedEnd = min($totalSize - 1, $expectedStart + $partSize - 1);
            $expectedSize = $expectedEnd - $expectedStart + 1;
            if (!isset($byNumber[$i])) {
                $missing[] = $i;
                continue;
            }
            if ((int)$byNumber[$i]['Size'] !== $expectedSize || (string)$byNumber[$i]['ETag'] === '') {
                $mismatched[] = $i;
                continue;
            }
            $completeParts[] = ['PartNumber' => $i, 'ETag' => (string)$byNumber[$i]['ETag']];
        }
        if ($missing || $mismatched) {
            UploadSessionStore::resetCompleting($redis, $uploadKey);
            return [
                'success' => false,
                'message' => 'error: upload parts incomplete',
                'missing' => $missing,
                'mismatched' => $mismatched,
            ];
        }
        try {
            $s3->completeMultipart($storageKey, $multipartId, $completeParts);
        } catch (\Throwable $e) {
            Logger::error('direct complete multipart failed: ' . $e->getMessage());
            self::abortSession($session);
            return ['success' => false, 'message' => 'error: unable to complete multipart upload'];
        }
        $asets = 's3::>' . $storageKey;
        // 直传内容安全：完成后读取真实对象前 64 字节做与代理上传一致的魔数/脚本校验
        $sample = StorageManager::readBytes($asets, 0, 64);
        try {
            if ($sample === null) {
                throw new \RuntimeException('unable to read stored sample');
            }
            self::assertSafeContent($sample, (string)$session['name']);
        } catch (\Throwable $e) {
            Logger::warning('direct upload content rejected', ['name' => (string)$session['name'], 'reason' => $e->getMessage()]);
            StorageManager::deleteRecord($asets);
            UploadSessionStore::delete($redis, $uploadKey);
            QuotaService::releaseUpload($uid, $uploadKey);
            return ['success' => false, 'message' => 'error: failed to upload file'];
        }
        return self::persistAndFinish($session, $asets, $totalSize);
    }

    /**
     * 代理上传完成 claimed 后的存储收尾 + 落库。
     * @param array<string,mixed> $session
     * @return array{success:bool,message:string}
     */
    private static function finalizeClaimed(array $session, string $uploadKey): array
    {
        $uid = (string)$session['uid'];
        $driverName = (string)$session['driver'];
        $storageKey = (string)$session['storage_key'];
        $tempKey = (string)$session['temp_key'];
        $totalSize = (int)$session['total'];
        $redis = RedisClient::connection();
        try {
            if ($driverName === 's3') {
                $parts = UploadSessionStore::partsForComplete($session);
                if (!$parts) {
                    throw new \RuntimeException('no parts to complete');
                }
                StorageManager::s3()->completeMultipart($storageKey, (string)$session['multipart_id'], $parts);
                $asets = 's3::>' . $storageKey;
            } else {
                $local = StorageManager::local();
                $actualSize = $local->size($tempKey);
                if ($actualSize !== $totalSize) {
                    $local->delete($tempKey);
                    throw new \RuntimeException('file size mismatch');
                }
                $local->move($tempKey, $storageKey);
                $asets = $storageKey;
            }
        } catch (\Throwable $e) {
            Logger::error('upload finalize storage failed: ' . $e->getMessage());
            if ($driverName === 's3' && !empty($session['multipart_id'])) {
                try {
                    StorageManager::s3()->abortMultipart($storageKey, (string)$session['multipart_id']);
                } catch (\Throwable $ignore) {
                }
            }
            QuotaService::releaseUpload($uid, $uploadKey);
            UploadSessionStore::delete($redis, $uploadKey);
            return ['success' => false, 'message' => 'error: unable to complete multipart upload'];
        }
        return self::persistAndFinish($session, $asets, $totalSize);
    }

    /**
     * 落库 + 释放预占 + 清理会话 + 审计/缩略图任务（代理与直传共用）。
     * @param array<string,mixed> $session
     * @return array{success:bool,message:string}
     */
    private static function persistAndFinish(array $session, string $asets, int $totalSize): array
    {
        $uid = (string)$session['uid'];
        $driverName = (string)$session['driver'];
        $uploadKey = (string)$session['upload_key'];
        $redis = RedisClient::connection();
        $sizeGb = $totalSize / (1024 * 1024 * 1024);
        $sizeMb = round($totalSize / (1024 * 1024), 6);
        $pwd = trim((string)$session['pwd']);
        if ($pwd === '') {
            $pwd = 'null';
        }
        $numd = $uid === 'visitor' ? 2 : -1;
        $time = date('Y-m-d H:i:s');
        $fileId = (string)$session['fileid'];

        try {
            Database::transaction(function () use ($uid, $fileId, $session, $pwd, $time, $asets, $numd, $sizeMb, $sizeGb) {
                $pdo = Database::pdo();
                if ($uid !== 'visitor') {
                    $userRepo = new UserRepository();
                    $user = $userRepo->findByIdForUpdate($pdo, $uid);
                    if ($user === null) {
                        throw new \RuntimeException('invalid userid');
                    }
                    $capacity = (float)($user['capacity'] ?? 0);
                    $used = (float)($user['capacityed'] ?? 0);
                    $vipActive = QuotaService::vipActive($user);
                    $limit = $vipActive ? $capacity * 1.5 : $capacity;
                    if ($used + $sizeGb > $limit + 1e-9) {
                        throw new \RuntimeException('not enough space');
                    }
                }
                (new FileRepository())->insert([
                    'id' => $fileId,
                    'names' => $session['name'],
                    'pwd' => $pwd,
                    'froms' => $uid,
                    'timei' => $time,
                    'asets' => $asets,
                    'numd' => $numd,
                    'isdic' => $session['dic'] ?? '/',
                    'sizes' => $sizeMb,
                    'hide_in_space' => (int)($session['hide_in_space'] ?? 0),
                ]);
                if ($uid !== 'visitor') {
                    (new UserRepository())->addCapacityUsed($uid, $sizeGb);
                }
            });
        } catch (\Throwable $e) {
            Logger::error('upload db failed: ' . $e->getMessage());
            StorageManager::deleteRecord($asets);
            QuotaService::releaseUpload($uid, $uploadKey);
            UploadSessionStore::delete($redis, $uploadKey);
            return ['success' => false, 'message' => 'error: not enough space'];
        }

        QuotaService::releaseUpload($uid, $uploadKey);
        UploadSessionStore::delete($redis, $uploadKey);
        AuditService::record(
            'file_upload',
            'file',
            $fileId,
            $uid,
            'name=' . $session['name'] . ' size=' . $totalSize . ' driver=' . $driverName . ' mode=' . (string)($session['mode'] ?? 'proxy')
        );
        $ext = strtolower(pathinfo((string)$session['name'], PATHINFO_EXTENSION));
        if (in_array($ext, \App\Services\ThumbnailService::IMAGE_EXTENSIONS, true)) {
            try {
                (new \App\Jobs\Queue())->push(\App\Jobs\GenerateThumbnailJob::class, ['file_id' => $fileId], 0, 3);
            } catch (\Throwable $e) {
                Logger::warning('enqueue thumbnail failed: ' . $e->getMessage());
            }
        }
        return ['success' => true, 'message' => 'file uploaded successfully'];
    }

    /**
     * 中止会话：abort S3 multipart、删除 Redis 会话、释放配额预占。
     * @param array<string,mixed> $session
     */
    private static function abortSession(array $session): void
    {
        $uid = (string)($session['uid'] ?? '');
        $uploadKey = (string)($session['upload_key'] ?? '');
        if (($session['driver'] ?? '') === 's3' && !empty($session['multipart_id'])) {
            try {
                StorageManager::s3()->abortMultipart((string)$session['storage_key'], (string)$session['multipart_id']);
            } catch (\Throwable $ignore) {
            }
        }
        if ($uploadKey !== '') {
            try {
                UploadSessionStore::delete(RedisClient::connection(), $uploadKey);
            } catch (\Throwable $ignore) {
            }
            if ($uid !== '') {
                QuotaService::releaseUpload($uid, $uploadKey);
            }
        }
    }

    /**
     * WebDAV 等直传通道复用的文件名与内容安全校验（P3 F-11）。
     * @return array{ok:bool,message:string}
     */
    public static function validateIncoming(string $fileName, string $sample): array
    {
        if (!Validator::fileName($fileName)) {
            return ['ok' => false, 'message' => 'invalid file name'];
        }
        if (!self::extensionAllowed($fileName)) {
            return ['ok' => false, 'message' => 'file type not allowed'];
        }
        try {
            self::assertSafeContent($sample, $fileName);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'dangerous file content'];
        }
        return ['ok' => true, 'message' => 'ok'];
    }

    private static function extensionAllowed(string $fileName): bool
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (in_array($ext, self::DENIED_EXT, true)) {
            return false;
        }
        // 双重扩展名（如 x.php.jpg）只在最后扩展名安全时继续，但禁止中间出现可执行扩展名
        $parts = explode('.', strtolower($fileName));
        foreach ($parts as $part) {
            if (in_array($part, self::DENIED_EXT, true)) {
                return false;
            }
        }
        return true;
    }

    public static function assertSafeContent(string $firstChunk, string $fileName): void
    {
        $sample = substr($firstChunk, 0, 64);
        if ($sample === '') {
            return;
        }
        if (str_starts_with($sample, '<?php') || str_starts_with($sample, '#!/')) {
            throw new \RuntimeException('dangerous file content');
        }
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = strtolower((string)finfo_buffer($finfo, $sample));
                finfo_close($finfo);
                foreach (self::DENIED_MIME_PATTERNS as $pattern) {
                    if ($mime === $pattern || str_contains($mime, 'php') && str_contains($mime, 'x-php')) {
                        throw new \RuntimeException('dangerous mime type: ' . $mime);
                    }
                }
            }
        }
    }

    public static function generateFileId(int $length = 7): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $repo = new FileRepository();
        do {
            $id = $letters[random_int(0, strlen($letters) - 1)];
            for ($i = 1; $i < $length; $i++) {
                $id .= $chars[random_int(0, strlen($chars) - 1)];
            }
        } while ($repo->idExists($id));
        return $id;
    }
}

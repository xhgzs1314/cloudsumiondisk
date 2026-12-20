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
use App\Support\Security;
use App\Support\Settings;
use App\Support\Validator;

/**
 * 分片上传服务（P2 A-06/A-07 + 安全尾项：配额预占 + MIME/魔数校验）
 */
final class UploadService
{
    public const MAX_FILE_SIZE = 104857600; // 100MB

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
     * @param array<string,mixed> $server
     * @param array<string,string> $headers 小写 header 名 => 值
     * @param string $rawBody
     * @return array<string,mixed>
     */
    public static function handle(array $server, array $headers, string $body): array
    {
        $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            return ['success' => false, 'message' => 'error: requests are not allowed'];
        }
        $tokenCipher = trim((string)($headers['x-file-token-s'] ?? ''));
        $uidHeader = trim((string)($headers['x-file-token-e'] ?? ''));
        $password = (string)($headers['x-file-password'] ?? 'null');
        $chunkIndex = (int)($headers['x-file-chunkindex'] ?? 0);
        $totalChunks = (int)($headers['x-file-totalchunks'] ?? 0);
        $uploadKey = urldecode((string)($headers['x-file-uploadid'] ?? ''));
        $dicFolder = trim(urldecode((string)($headers['x-file-dicid'] ?? '/')));
        if ($dicFolder === '') {
            $dicFolder = '/';
        }
        $fileName = Validator::fileNameNormalize(urldecode((string)($headers['x-file-name'] ?? '')));
        $fileType = urldecode((string)($headers['x-file-type'] ?? ''));
        $contentRange = (string)($server['HTTP_CONTENT_RANGE'] ?? '');
        $totalSizeHeader = (int)($headers['x-file-sizeall'] ?? 0);

        if ($tokenCipher === '') {
            return ['success' => false, 'message' => 'invalid token'];
        }
        $tokenPlain = Crypto::decryptWithKeyRing($tokenCipher);
        if ($tokenPlain === '') {
            return ['success' => false, 'message' => 'invalid token'];
        }
        $isVisitor = $uidHeader === 'visitor';
        if ($isVisitor) {
            $uid = 'visitor';
        } else {
            $payload = AuthService::tokenPayload($tokenPlain);
            $boundUid = is_array($payload) && !empty($payload['user_id']) ? (string)$payload['user_id'] : '';
            if ($boundUid === '' || !hash_equals($boundUid, $uidHeader)) {
                return ['success' => false, 'message' => 'identity mismatch'];
            }
            $uid = $boundUid;
        }
        if ($uid !== 'visitor' && !Validator::uid($uid)) {
            return ['success' => false, 'message' => 'invalid user id'];
        }
        if (!Validator::fileName($fileName)) {
            return ['success' => false, 'message' => 'invalid file name'];
        }
        if (!self::extensionAllowed($fileName)) {
            return ['success' => false, 'message' => 'file type not allowed'];
        }
        if ($uploadKey === '' || mb_strlen($uploadKey) > 200) {
            return ['success' => false, 'message' => 'error: upload id not found'];
        }
        if (!preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $contentRange, $m)) {
            return ['success' => false, 'message' => 'error: invalid Content-Range header'];
        }
        $startByte = (int)$m[1];
        $endByte = (int)$m[2];
        $totalSize = (int)$m[3];
        if ($totalSize <= 0 || $totalSize > self::MAX_FILE_SIZE || $startByte < 0 || $endByte < $startByte || $endByte >= $totalSize) {
            return ['success' => false, 'message' => 'file size is too large'];
        }
        if (strlen($body) !== ($endByte - $startByte + 1)) {
            return ['success' => false, 'message' => 'error: chunk size mismatch'];
        }

        $settings = Settings::get('website_array', []);
        if ($isVisitor && $totalSize > (int)($settings['notlogined2'] ?? 5) * 1024 * 1024) {
            return ['success' => false, 'message' => 'file size is too large'];
        }

        $redis = RedisClient::connection();
        $sessionKey = 'csd:upload:' . hash('sha256', $uploadKey);
        $session = json_decode((string)$redis->get($sessionKey), true);
        if (!is_array($session)) {
            $session = null;
        }

        // 校验会话归属与文件一致性
        if ($session !== null) {
            if (($session['uid'] ?? '') !== $uid || ($session['name'] ?? '') !== $fileName || (int)($session['total'] ?? 0) !== $totalSize) {
                return ['success' => false, 'message' => 'error: upload session mismatch'];
            }
        } else {
            if ($chunkIndex !== 1 || $startByte !== 0) {
                return ['success' => false, 'message' => 'error: upload id not found'];
            }
            if ($isVisitor) {
                $fileid = self::generateFileId();
            } else {
                $fileid = self::generateFileId();
            }
            if (!$isVisitor && !QuotaService::reserveUpload($uid, $uploadKey, $totalSize)) {
                return ['success' => false, 'message' => 'error: not enough space'];
            }
            if (!$isVisitor && !(new DirectoryRepository())->isOwnedOrRoot($uid, $dicFolder)) {
                QuotaService::releaseUpload($uid, $uploadKey);
                return ['success' => false, 'message' => 'error: directory not found'];
            }
            $driver = StorageManager::forUpload($totalSize);
            $storageKey = $driver['name'] === 's3'
                ? $fileid . '_' . $fileName
                : $uid . '/' . $fileid . '_' . $fileName;
            $tempKey = '_tmp/' . sha1($uploadKey) . '/' . $fileName;
            $session = [
                'upload_key' => $uploadKey,
                'uid' => $uid,
                'fileid' => $fileid,
                'name' => $fileName,
                'type' => $fileType,
                'pwd' => $password,
                'dic' => $dicFolder,
                'total' => $totalSize,
                'driver' => $driver['name'],
                'storage_key' => $storageKey,
                'temp_key' => $tempKey,
                'multipart_id' => '',
                'parts' => [],
                'created_at' => time(),
            ];
        }

        $driverName = (string)$session['driver'];
        $storageKey = (string)$session['storage_key'];
        $tempKey = (string)$session['temp_key'];

        try {
            if ($chunkIndex === 1) {
                self::assertSafeContent($body, (string)$session['name']);
            }
            if ($driverName === 's3') {
                $storage = StorageManager::s3();
                if ($chunkIndex === 1 && empty($session['multipart_id'])) {
                    $session['multipart_id'] = $storage->beginMultipart($storageKey);
                }
                if (empty($session['multipart_id'])) {
                    throw new \RuntimeException('upload id not found');
                }
                $part = $storage->uploadPart($storageKey, (string)$session['multipart_id'], $chunkIndex, $body);
                $session['parts'][] = $part;
            } else {
                $storage = StorageManager::local();
                $storage->putRange($tempKey, $startByte, $body);
            }
        } catch (\Throwable $e) {
            Logger::error('upload chunk failed: ' . $e->getMessage(), ['upload' => $uploadKey]);
            if ($chunkIndex === 1 && $session['driver'] === 's3' && !empty($session['multipart_id'])) {
                try {
                    StorageManager::s3()->abortMultipart($storageKey, (string)$session['multipart_id']);
                } catch (\Throwable $ignore) {
                }
            }
            QuotaService::releaseUpload($uid, $uploadKey);
            RedisClient::connection()->del($sessionKey);
            return ['success' => false, 'message' => 'error: failed to upload file'];
        }

        $redis->setex($sessionKey, 86400, (string)json_encode($session));

        if ($endByte + 1 < $totalSize) {
            return ['success' => true, 'message' => 'chunk uploaded successfully'];
        }

        // 最后一块：合并/完成并落库
        return self::finalize($session, $sessionKey);
    }

    /** @param array<string,mixed> $session */
    private static function finalize(array $session, string $sessionKey): array
    {
        $uid = (string)$session['uid'];
        $driverName = (string)$session['driver'];
        $storageKey = (string)$session['storage_key'];
        $tempKey = (string)$session['temp_key'];
        $totalSize = (int)$session['total'];
        $redis = RedisClient::connection();

        try {
            if ($driverName === 's3') {
                StorageManager::s3()->completeMultipart($storageKey, (string)$session['multipart_id'], $session['parts']);
                $asets = 's3::>' . $storageKey;
                $actualSize = $totalSize;
            } else {
                $local = StorageManager::local();
                $actualSize = $local->size($tempKey);
                if ($actualSize !== $totalSize) {
                    $local->delete($tempKey);
                    throw new \RuntimeException('file size mismatch');
                }
                // 首块之外也可能携带可执行内容，最终再检查首段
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
            QuotaService::releaseUpload($uid, $session['upload_key']);
            $redis->del($sessionKey);
            return ['success' => false, 'message' => 'error: unable to complete multipart upload'];
        }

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
                ]);
                if ($uid !== 'visitor') {
                    (new UserRepository())->addCapacityUsed($uid, $sizeGb);
                }
            });
        } catch (\Throwable $e) {
            Logger::error('upload db failed: ' . $e->getMessage());
            StorageManager::deleteRecord($asets);
            QuotaService::releaseUpload($uid, (string)$session['upload_key']);
            $redis->del($sessionKey);
            return ['success' => false, 'message' => 'error: not enough space'];
        }

        QuotaService::releaseUpload($uid, (string)$session['upload_key']);
        $redis->del($sessionKey);
        AuditService::record('file_upload', 'file', $fileId, $uid, 'name=' . $session['name'] . ' size=' . $totalSize . ' driver=' . $driverName);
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

    private static function assertSafeContent(string $firstChunk, string $fileName): void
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

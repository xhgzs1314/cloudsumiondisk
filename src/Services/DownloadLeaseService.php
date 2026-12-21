<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\FileRepository;
use App\Storage\S3Storage;
use App\Storage\StorageManager;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\RedisClient;

/**
 * 第五轮：下载分片租约服务（控制面/数据面分离）
 *
 * 首次请求复用 FileService::prepareDownload 完成鉴权、提取码、访客次数与流量预扣，
 * 随后签发 HMAC 票据；后续按 offset 申请租约：
 *  - VIP/不限速：一次签发整个剩余区间（Range 绑定预签名）。
 *  - 限速用户：Redis Lua 令牌桶按档位速率充能，仅在令牌足够时消费并签发对应字节区间的
 *    Range 绑定预签名 URL（Range 头在 SigV4 签名内，客户端无法扩大范围），PHP 请求不 sleep。
 */
final class DownloadLeaseService
{
    public const TICKET_TTL = 3600;
    public const URL_TTL = 300;
    public const MAX_LEASE_BYTES = 8388608; // 8MB

    private const TOKEN_BUCKET_LUA = <<<'LUA'
local data = redis.call('HMGET', KEYS[1], 'tokens', 'ts')
local burst = tonumber(ARGV[3])
local rate = tonumber(ARGV[2])
local now = tonumber(ARGV[1])
local desired = tonumber(ARGV[4])
local minGrant = tonumber(ARGV[5])
local ttl = tonumber(ARGV[6])
local tokens = tonumber(data[1])
local ts = tonumber(data[2])
if tokens == nil then tokens = burst end
if ts == nil then ts = now end
local elapsed = (now - ts) / 1000
if elapsed < 0 then elapsed = 0 end
local available = tokens + elapsed * rate
if available > burst then available = burst end
if available < minGrant then
  local need = minGrant - available
  local waitMs = math.ceil(need / rate * 1000)
  if waitMs < 1 then waitMs = 1 end
  redis.call('HSET', KEYS[1], 'tokens', string.format('%.3f', available))
  redis.call('HSET', KEYS[1], 'ts', tostring(now))
  redis.call('EXPIRE', KEYS[1], ttl)
  return {0, 0, waitMs}
end
local grant = math.floor(math.min(desired, available))
if grant < 1 then grant = 1 end
if grant > desired then grant = desired end
available = available - grant
redis.call('HSET', KEYS[1], 'tokens', string.format('%.3f', available))
redis.call('HSET', KEYS[1], 'ts', tostring(now))
redis.call('EXPIRE', KEYS[1], ttl)
return {1, grant, 0}
LUA;

    /**
     * 令牌桶消费（Redis Lua 原子）。返回本次授权字节数与建议等待毫秒。
     * @return array{grant:int,wait_ms:int}
     */
    public static function consumeTokens(
        string $key,
        int $rateBps,
        int $burstBytes,
        int $desiredBytes,
        int $minGrantBytes,
        int $nowMs,
        int $ttl = 3600
    ): array {
        $redis = RedisClient::connection();
        $result = $redis->eval(self::TOKEN_BUCKET_LUA, [
            $key,
            (string)$nowMs,
            (string)max(1, $rateBps),
            (string)max(1, $burstBytes),
            (string)max(1, $desiredBytes),
            (string)max(1, $minGrantBytes),
            (string)$ttl,
        ], 1);
        if (!is_array($result) || count($result) < 3) {
            return ['grant' => 0, 'wait_ms' => 100];
        }
        return ['grant' => (int)$result[1], 'wait_ms' => (int)$result[2]];
    }

    /** @param array<string,mixed> $payload */
    public static function issueTicket(array $payload): string
    {
        $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, self::ticketKey());
        return $encoded . '.' . $sig;
    }

    /** @return array<string,mixed>|null */
    public static function verifyTicket(string $ticket): ?array
    {
        $parts = explode('.', $ticket, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$encoded, $sig] = $parts;
        $expected = hash_hmac('sha256', $encoded, self::ticketKey());
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return null;
        }
        if ((int)($payload['exp'] ?? 0) < time()) {
            return null;
        }
        if (empty($payload['file_id']) || empty($payload['jti']) || !isset($payload['size'])) {
            return null;
        }
        return $payload;
    }

    private static function ticketKey(): string
    {
        $key = (string)Config::get('app_key', '');
        if ($key === '') {
            $key = 'csd-download-lease-fallback-key';
        }
        return hash_hmac('sha256', 'csd-download-lease-ticket', $key, true);
    }

    /**
     * 处理一次租约请求。
     *
     * 支持两种入口：
     *  - 控制台/分享空间文件：`id=<encId>&pwd=<code>`（首次）→ `ticket=<t>&offset=<n>`（续租）
     *  - 分享链接（P4）：`share=<token>[&file=<encFileId>]`（首次）→ `ticket=<t>&offset=<n>`（续租）
     * 非 S3（本地存储）返回 `mode=proxy` 与代理下载地址，由浏览器回退原代理路径。
     *
     * @param array<string,mixed> $params query 参数（id/pwd/ticket/offset/share/file）
     * @return array{status:int,json:array<string,mixed>}
     */
    public static function handle(array $params, ?string $viewerUid): array
    {
        $ticket = trim((string)($params['ticket'] ?? ''));
        $payload = null;
        $size = 0;
        $name = '';
        if ($ticket !== '') {
            $payload = self::verifyTicket($ticket);
            if ($payload === null) {
                return ['status' => 401, 'json' => ['success' => false, 'message' => '租约票据无效或已过期']];
            }
            $fileRow = (new FileRepository())->findById((string)$payload['file_id']);
            if ($fileRow === null) {
                return ['status' => 404, 'json' => ['success' => false, 'message' => 'File not found.']];
            }
            if (($payload['source'] ?? 'file') === 'share') {
                $shareError = self::validateShareTicket($payload, $fileRow);
                if ($shareError !== null) {
                    return $shareError;
                }
            }
            $target = StorageManager::forRecord((string)$fileRow['asets']);
            if (($target['driver'] ?? '') !== 's3') {
                return ['status' => 409, 'json' => ['success' => false, 'message' => '该文件不在对象存储，请使用代理下载']];
            }
            $size = (int)$payload['size'];
            $name = (string)($payload['name'] ?? $fileRow['names']);
        } else {
            $shareToken = trim((string)($params['share'] ?? ''));
            $shareFile = trim((string)($params['file'] ?? ''));
            if ($shareToken !== '') {
                $resolved = ShareService::resolveLink($shareToken);
                if (($resolved['state'] ?? 'missing') !== 'active') {
                    $message = match ((string)($resolved['state'] ?? 'missing')) {
                        'expired' => '分享链接已过期',
                        'revoked' => '分享链接已撤销',
                        'invalid' => '分享资源已失效',
                        default => '分享链接不存在',
                    };
                    return ['status' => 404, 'json' => ['success' => false, 'message' => $message]];
                }
                $row = $resolved['row'];
                if (ShareService::linkRequiresPassword($row) && !ShareService::isLinkUnlocked($shareToken, $row)) {
                    return ['status' => 403, 'json' => ['success' => false, 'message' => '该分享需要访问密码，请先输入密码。']];
                }
                if (strtolower((string)($row['permission'] ?? 'view')) !== 'download') {
                    return ['status' => 403, 'json' => ['success' => false, 'message' => '该分享仅允许在线查看，未开放下载。']];
                }
                $file = null;
                if ((string)$row['resource_type'] === 'file' && isset($resolved['file'])) {
                    $file = $resolved['file'];
                } elseif ($shareFile !== '') {
                    $rawFileId = Crypto::decodeId($shareFile);
                    if ($rawFileId !== '') {
                        $file = (new FileRepository())->findOwned((string)$row['user_id'], $rawFileId);
                    }
                }
                if ($file === null) {
                    return ['status' => 404, 'json' => ['success' => false, 'message' => '文件不存在或已删除。']];
                }
                if (!ShareService::linkAllowsFile($row, $file)) {
                    return ['status' => 403, 'json' => ['success' => false, 'message' => '文件不在该分享范围内。']];
                }
                $fallbackUrl = '/shared/' . rawurlencode($shareToken) . '/download';
                if ((string)$row['resource_type'] !== 'file' && $shareFile !== '') {
                    $fallbackUrl .= '?file=' . rawurlencode($shareFile);
                }
                $target = StorageManager::forRecord((string)$file['asets']);
                if (($target['driver'] ?? '') !== 's3') {
                    return ['status' => 200, 'json' => [
                        'success' => true,
                        'mode' => 'proxy',
                        'download_url' => $fallbackUrl,
                        'message' => '本地存储文件请走代理下载',
                    ]];
                }
                $prep = FileService::prepareLinkDownload($row, $file, $viewerUid);
                if (!$prep['ok']) {
                    return self::prepErrorResponse((int)($prep['status'] ?? 400), (string)($prep['error'] ?? '下载校验失败'));
                }
                $size = (int)$prep['size'];
                $name = (string)$prep['name'];
                $payload = [
                    'v' => 2,
                    'source' => 'share',
                    'share_token' => $shareToken,
                    'share_file' => $shareFile,
                    'jti' => bin2hex(random_bytes(8)),
                    'file_id' => (string)$file['id'],
                    'uid' => $viewerUid ?? '',
                    'name' => $name,
                    'size' => $size,
                    'speed' => max(1024, (int)$prep['speed']),
                    'flag' => (int)($prep['speed_flag'] ?? -1),
                    'exp' => time() + self::TICKET_TTL,
                ];
                $ticket = self::issueTicket($payload);
            } else {
                $encId = trim((string)($params['id'] ?? ($params['file'] ?? '')));
                if ($encId === '') {
                    return ['status' => 400, 'json' => ['success' => false, 'message' => '缺少文件 id']];
                }
                $pwd = (string)($params['pwd'] ?? '');
                // 本地存储直接回退代理路径（不在这里扣流量，避免二次扣费）
                $fileId = Crypto::decodeId($encId);
                $existing = $fileId !== '' ? (new FileRepository())->findById($fileId) : null;
                if ($existing !== null && !str_starts_with((string)$existing['asets'], 's3::>')) {
                    $url = '/files/?' . rawurlencode($encId) . ($pwd !== '' ? '&pwd=' . rawurlencode($pwd) : '');
                    return ['status' => 200, 'json' => [
                        'success' => true,
                        'mode' => 'proxy',
                        'download_url' => $url,
                        'message' => '本地存储文件请走代理下载',
                    ]];
                }
                $rawQuery = rawurlencode($encId) . ($pwd !== '' ? '&pwd=' . rawurlencode($pwd) : '');
                $prep = FileService::prepareDownload($rawQuery, $viewerUid);
                if (!$prep['ok']) {
                    return self::prepErrorResponse(400, (string)($prep['error'] ?? '下载校验失败'));
                }
                $target = $prep['target'];
                if (($target['driver'] ?? '') !== 's3') {
                    $url = '/files/?' . rawurlencode($encId) . ($pwd !== '' ? '&pwd=' . rawurlencode($pwd) : '');
                    return ['status' => 200, 'json' => [
                        'success' => true,
                        'mode' => 'proxy',
                        'download_url' => $url,
                        'message' => '本地存储文件请走代理下载',
                    ]];
                }
                $fileRow = $prep['file'];
                $size = (int)$prep['size'];
                $name = (string)$prep['name'];
                $payload = [
                    'v' => 2,
                    'source' => 'file',
                    'jti' => bin2hex(random_bytes(8)),
                    'file_id' => (string)$fileRow['id'],
                    'uid' => $viewerUid ?? '',
                    'name' => $name,
                    'size' => $size,
                    'speed' => max(1024, (int)$prep['speed']),
                    'flag' => (int)($prep['speed_flag'] ?? -1),
                    'exp' => time() + self::TICKET_TTL,
                ];
                $ticket = self::issueTicket($payload);
            }
        }

        $offset = (int)($params['offset'] ?? 0);
        if ($offset < 0 || $offset > $size) {
            return ['status' => 416, 'json' => ['success' => false, 'message' => 'offset 越界', 'size' => $size]];
        }
        $base = [
            'success' => true,
            'mode' => 'range-lease',
            'ticket' => $ticket,
            'name' => $name,
            'size' => $size,
            'offset' => $offset,
            'unlimited' => false,
            'limit_bps' => 0,
            'leases' => [],
            'wait_ms' => 0,
            'eof' => $offset >= $size,
        ];
        if ($offset >= $size) {
            return ['status' => 200, 'json' => $base];
        }
        $payload = is_array($payload) ? $payload : [];
        $unlimited = ((int)($payload['flag'] ?? -1) === 0);
        $limit = max(1024, (int)($payload['speed'] ?? 1024));
        $remaining = $size - $offset;
        if ($unlimited) {
            $grant = min($remaining, self::MAX_LEASE_BYTES);
            $waitMs = 0;
            $base['unlimited'] = true;
        } else {
            $burst = max(65536, min(self::MAX_LEASE_BYTES, $limit * 2));
            $desired = min($remaining, $burst);
            // 每次至少发放约 1 秒速率对应的字节（上限 burst），降低慢速档位下的控制面请求数
            $minGrant = min($desired, max(16384, (int)ceil($limit)));
            $bucketKey = 'csd:dl:lease:' . (string)($payload['jti'] ?? '');
            $consumed = self::consumeTokens(
                $bucketKey,
                $limit,
                $burst,
                $desired,
                $minGrant,
                (int)floor(microtime(true) * 1000),
                7200
            );
            $grant = (int)$consumed['grant'];
            $waitMs = (int)$consumed['wait_ms'];
            $base['limit_bps'] = $limit;
        }
        if ($grant <= 0) {
            $base['wait_ms'] = max(1, $waitMs);
            return ['status' => 200, 'json' => $base];
        }
        $start = $offset;
        $end = $offset + $grant - 1;
        try {
            /** @var S3Storage $storage */
            $storage = $target['storage'];
            $url = $storage->presignedRangeUrl((string)$target['key'], $start, $end, self::URL_TTL);
        } catch (\Throwable $e) {
            \App\Support\Logger::error('lease presign failed: ' . $e->getMessage());
            return ['status' => 500, 'json' => ['success' => false, 'message' => '生成下载租约失败']];
        }
        $base['leases'] = [[
            'offset' => $start,
            'end' => $end,
            'bytes' => $end - $start + 1,
            'range' => 'bytes=' . $start . '-' . $end,
            'url' => $url,
            'expires_at' => time() + self::URL_TTL,
        ]];
        $base['eof'] = ($end + 1) >= $size;
        return ['status' => 200, 'json' => $base];
    }

    /**
     * 续租分享链接票据时重新校验链接状态/密码/权限/文件范围，撤销或过期后立即失效。
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $fileRow
     * @return array{status:int,json:array<string,mixed>}|null 返回 null 表示校验通过
     */
    private static function validateShareTicket(array $payload, array $fileRow): ?array
    {
        $shareToken = (string)($payload['share_token'] ?? '');
        $resolved = ShareService::resolveLink($shareToken);
        if (($resolved['state'] ?? 'missing') !== 'active') {
            return ['status' => 403, 'json' => ['success' => false, 'message' => '分享链接已失效']];
        }
        $row = $resolved['row'];
        if (ShareService::linkRequiresPassword($row) && !ShareService::isLinkUnlocked($shareToken, $row)) {
            return ['status' => 403, 'json' => ['success' => false, 'message' => '该分享需要访问密码，请先输入密码。']];
        }
        if (strtolower((string)($row['permission'] ?? 'view')) !== 'download') {
            return ['status' => 403, 'json' => ['success' => false, 'message' => '该分享仅允许在线查看，未开放下载。']];
        }
        if (!ShareService::linkAllowsFile($row, $fileRow)) {
            return ['status' => 403, 'json' => ['success' => false, 'message' => '文件不在该分享范围内。']];
        }
        return null;
    }

    /**
     * 预检失败映射为 HTTP 状态：密码 403、不存在 404、限速/额度 429，其余 400。
     * @return array{status:int,json:array<string,mixed>}
     */
    private static function prepErrorResponse(int $preferredStatus, string $error): array
    {
        $status = $preferredStatus;
        if (str_contains($error, 'PASSWORD') || str_contains($error, '未开放下载') || str_contains($error, '不允许访问')) {
            $status = 403;
        } elseif (str_contains($error, 'not found') || str_contains($error, 'File not found') || str_contains($error, '不存在')) {
            $status = 404;
        } elseif (str_contains($error, 'speed limit') || str_contains($error, 'limit')) {
            $status = 429;
        }
        if ($status < 400) {
            $status = 400;
        }
        return ['status' => $status, 'json' => ['success' => false, 'message' => $error]];
    }
}

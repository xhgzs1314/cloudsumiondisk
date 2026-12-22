<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\FileRepository;
use App\Storage\S3Storage;
use App\Storage\StorageManager;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\RateLimiter;
use App\Support\RedisClient;
use App\Support\Security;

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
    // 第七轮：票据 10 分钟滑动有效期（每次成功授权顺延），预签名 URL 压到 60 秒。
    public const TICKET_TTL = 600;
    public const URL_TTL = 60;
    public const MAX_LEASE_BYTES = 8388608; // 8MB
    public const TICKET_VERSION = 3;
    public const MAX_RENEW = 600;
    public const ISSUE_LIMIT = 300; // 单主体/IP 每分钟最多签发票据数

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
     * 第七轮：区间单调 + 令牌桶合一的原子授权脚本。
     * KEYS[1]=进度键(hi)，KEYS[2]=令牌桶键；ARGV: now,rate,burst,desired,minGrant,
     * bucketTtl,offset,progressTtl,unlimited(1/0)。返回 {status,grant,wait_ms}：
     * status=2 表示 offset 与票据进度不连续（409），status=1 表示正常。
     */
    private const LEASE_GRANT_LUA = <<<'LUA'
local cur = tonumber(redis.call('GET', KEYS[1]) or '0')
local want = tonumber(ARGV[7])
if cur ~= want then return {2, 0, 0} end
local desired = tonumber(ARGV[4])
local grant = 0
local wait = 0
if ARGV[9] == '1' then
  grant = desired
else
  local rate = tonumber(ARGV[2])
  local burst = tonumber(ARGV[3])
  local now = tonumber(ARGV[1])
  local minGrant = tonumber(ARGV[5])
  local data = redis.call('HMGET', KEYS[2], 'tokens', 'ts')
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
    wait = math.ceil(need / rate * 1000)
    if wait < 1 then wait = 1 end
    redis.call('HSET', KEYS[2], 'tokens', string.format('%.3f', available))
    redis.call('HSET', KEYS[2], 'ts', tostring(now))
    redis.call('EXPIRE', KEYS[2], tonumber(ARGV[6]))
    return {1, 0, wait}
  end
  grant = math.floor(math.min(desired, available))
  if grant < 1 then grant = 1 end
  if grant > desired then grant = desired end
  available = available - grant
  redis.call('HSET', KEYS[2], 'tokens', string.format('%.3f', available))
  redis.call('HSET', KEYS[2], 'ts', tostring(now))
  redis.call('EXPIRE', KEYS[2], tonumber(ARGV[6]))
end
redis.call('SET', KEYS[1], tostring(want + grant), 'EX', tonumber(ARGV[8]))
return {1, grant, 0}
LUA;

    /**
     * 令牌桶消费（Redis Lua 原子，保留供算法单测与工具直接调用）。返回本次授权字节数与建议等待毫秒。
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

    /**
     * 第七轮：原子授权（进度校验 + 令牌桶消费 + hi 推进一次完成）。
     * Redis 不可用时返回 unavailable=true，交由调用方转换为受控响应，
     * 避免连接异常穿透为未捕获异常并产生 500；此时不签发任何区间，保持速率与进度约束。
     * @return array{conflict:bool,grant:int,wait_ms:int,unavailable:bool}
     */
    public static function consumeLeaseGrant(
        string $progressKey,
        string $bucketKey,
        int $rateBps,
        int $burstBytes,
        int $desiredBytes,
        int $minGrantBytes,
        int $offset,
        bool $unlimited,
        int $nowMs,
        int $ttl = 7200
    ): array {
        try {
            $redis = RedisClient::connection();
            $result = $redis->eval(self::LEASE_GRANT_LUA, [
                $progressKey,
                $bucketKey,
                (string)$nowMs,
                (string)max(1, $rateBps),
                (string)max(1, $burstBytes),
                (string)max(1, $desiredBytes),
                (string)max(1, $minGrantBytes),
                (string)$ttl,
                (string)$offset,
                (string)$ttl,
                $unlimited ? '1' : '0',
            ], 2);
        } catch (\Throwable $e) {
            \App\Support\Logger::error('lease grant unavailable: ' . $e->getMessage());
            return ['conflict' => false, 'grant' => 0, 'wait_ms' => 1000, 'unavailable' => true];
        }
        if (!is_array($result) || count($result) < 3) {
            return ['conflict' => false, 'grant' => 0, 'wait_ms' => 100, 'unavailable' => true];
        }
        return [
            'conflict' => (int)$result[0] === 2,
            'grant' => (int)$result[1],
            'wait_ms' => (int)$result[2],
            'unavailable' => false,
        ];
    }

    public static function progressKey(string $jti): string
    {
        return 'csd:dl:prog:' . $jti;
    }

    /** 首次签发时初始化原子进度；Redis 不可用时保持 fail-open（后续由票据 hi 兜底）。 */
    public static function initProgress(string $jti, int $ttl): void
    {
        try {
            RedisClient::connection()->setex(self::progressKey($jti), max(1, $ttl), '0');
        } catch (\Throwable $e) {
            \App\Support\Logger::error('lease progress init failed: ' . $e->getMessage());
        }
    }

    /** @param array<string,mixed> $payload */
    public static function issueTicket(array $payload): string
    {
        $keys = self::ticketKeys();
        $kid = array_key_first($keys);
        $payload['kid'] = $kid;
        $payload['v'] = self::TICKET_VERSION;
        $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, self::deriveTicketKey((string)$keys[$kid]));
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
        $matchedKid = null;
        foreach (self::ticketKeys() as $kid => $rawKey) {
            if (hash_equals(hash_hmac('sha256', $encoded, self::deriveTicketKey($rawKey)), $sig)) {
                $matchedKid = (string)$kid;
                break;
            }
        }
        if ($matchedKid === null) {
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
        if (isset($payload['kid']) && (string)$payload['kid'] !== $matchedKid) {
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

    /**
     * 票据密钥环：当前 app_key + app_keys 旧密钥。
     * 缺失全部密钥时拒绝签发/校验（不再退化为源码常量）。
     * @return array<string,string> kid => 原始密钥
     */
    private static function ticketKeys(): array
    {
        $keys = [];
        $current = (string)Config::get('app_key', '');
        if ($current !== '') {
            $keys[self::kidOf($current)] = $current;
        }
        $legacy = Config::get('app_keys', []);
        if (is_array($legacy)) {
            foreach ($legacy as $raw) {
                $raw = (string)$raw;
                if ($raw !== '') {
                    $keys[self::kidOf($raw)] = $raw;
                }
            }
        }
        if ($keys === []) {
            throw new \RuntimeException('app_key 未配置，拒绝签发/校验下载租约票据');
        }
        return $keys;
    }

    private static function kidOf(string $rawKey): string
    {
        return substr(hash('sha256', $rawKey), 0, 8);
    }

    private static function deriveTicketKey(string $rawKey): string
    {
        return hash_hmac('sha256', 'csd-download-lease-ticket', $rawKey, true);
    }

    /** 第七轮：桶与票据解耦，锚在主体+文件；匿名按 IP 聚合。 */
    public static function bucketKey(array $payload, ?string $viewerUid): string
    {
        $subject = (string)($viewerUid ?? '');
        if ($subject === '') {
            $subject = 'ip:' . substr(hash('sha256', Security::clientIp()), 0, 16);
        } else {
            $subject = 'u:' . $subject;
        }
        return 'csd:dl:rate:' . $subject . ':f' . (string)($payload['file_id'] ?? '');
    }

    /** @return array{ip:string,ua:string} */
    public static function bindFingerprint(): array
    {
        return [
            'ip' => substr(hash('sha256', Security::clientIp()), 0, 8),
            'ua' => substr(hash('sha256', Security::userAgent()), 0, 8),
        ];
    }

    /** 续租下限按最小发放粒度估算，慢速档位大文件也不会中途被硬拒。 */
    public static function maxRenewFor(int $size): int
    {
        return max(self::MAX_RENEW, (int)ceil($size / 16384) + 100);
    }

    /**
     * 续租上限以票据签发时写入的 max_renew 为准；缺字段时按文件大小回算。
     * 不再用固定 600 判定，避免大文件在慢速档位下产生成百上千条假异常审计。
     */
    public static function renewCapOf(array $payload): int
    {
        $cap = (int)($payload['max_renew'] ?? 0);
        return $cap > 0 ? $cap : self::maxRenewFor((int)($payload['size'] ?? 0));
    }

    /** @return array{status:int,json:array<string,mixed>}|null */
    private static function checkIssueLimit(?string $viewerUid): ?array
    {
        $identity = (string)($viewerUid ?? '') . '|' . Security::clientIp();
        if (!RateLimiter::allow('lease_issue', $identity, self::ISSUE_LIMIT, 60)) {
            return ['status' => 429, 'json' => ['success' => false, 'message' => '租约票据发放过于频繁，请稍后再试']];
        }
        return null;
    }

    /** R7：IP/UA 变化只记异常，不硬拒（移动网络会换 IP）。 */
    private static function auditWeakBinding(array $payload, ?string $viewerUid): void
    {
        $bind = $payload['bind'] ?? null;
        if (!is_array($bind)) {
            return;
        }
        $now = self::bindFingerprint();
        if (($bind['ip'] ?? '') !== $now['ip'] || ($bind['ua'] ?? '') !== $now['ua']) {
            AuditService::record(
                'lease_anomaly',
                'file',
                (string)($payload['file_id'] ?? ''),
                $viewerUid,
                'kind=bind_change jti=' . (string)($payload['jti'] ?? '')
            );
        }
        if ((int)($payload['renew'] ?? 0) > self::renewCapOf($payload)) {
            AuditService::record(
                'lease_anomaly',
                'file',
                (string)($payload['file_id'] ?? ''),
                $viewerUid,
                'kind=excessive_renew max=' . self::renewCapOf($payload) . ' jti=' . (string)($payload['jti'] ?? '')
            );
        }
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
            // D1/R1：票据是不记名凭证的缺口——续租必须比对签发主体（匿名票 uid='' 对匿名调用者）。
            $ticketUid = (string)($payload['uid'] ?? '');
            $callerUid = (string)($viewerUid ?? '');
            if (!hash_equals($ticketUid, $callerUid)) {
                return ['status' => 401, 'json' => ['success' => false, 'message' => '租约票据与当前主体不匹配']];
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
            // 旧版票据（v1/v2）无区间锚点，必须重新走首次鉴权换取 v3 票据。
            if ((int)($payload['v'] ?? 1) < self::TICKET_VERSION
                || !isset($payload['hi']) || !isset($payload['granted']) || !isset($payload['max_bytes'])) {
                return ['status' => 401, 'json' => ['success' => false, 'message' => '租约票据版本过旧，请重新发起下载']];
            }
            if ((int)($payload['renew'] ?? 0) >= self::renewCapOf($payload)) {
                return ['status' => 409, 'json' => ['success' => false, 'message' => '租约续租次数已达上限，请重新发起下载']];
            }
            $target = StorageManager::forRecord((string)$fileRow['asets']);
            if (($target['driver'] ?? '') !== 's3') {
                return ['status' => 409, 'json' => ['success' => false, 'message' => '该文件不在对象存储，请使用代理下载']];
            }
            // D2/R2：区间上界以资源为准；票据自述 size 只允许存储换算误差（MB 保留 6 位小数）。
            $dbSize = (int)round((float)($fileRow['sizes'] ?? 0) * 1048576);
            $ticketSize = (int)$payload['size'];
            $authoritativeSize = $dbSize > 0 ? $dbSize : $ticketSize;
            if ($dbSize > 0 && abs($authoritativeSize - $ticketSize) > 1024) {
                return ['status' => 409, 'json' => ['success' => false, 'message' => '文件大小已变更，请重新发起下载']];
            }
            $size = $authoritativeSize;
            $name = (string)($payload['name'] ?? $fileRow['names']);
            self::auditWeakBinding($payload, $viewerUid);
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
                if (!ShareService::linkAccessAllowed($row, $viewerUid)) {
                    return ['status' => 403, 'json' => ['success' => false, 'message' => '该分享仅向已登录用户开放，请先登录。']];
                }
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
                $issueError = self::checkIssueLimit($viewerUid);
                if ($issueError !== null) {
                    return $issueError;
                }
                $size = (int)$prep['size'];
                $name = (string)$prep['name'];
                $jti = bin2hex(random_bytes(8));
                $payload = [
                    'v' => self::TICKET_VERSION,
                    'source' => 'share',
                    'share_token' => $shareToken,
                    'share_file' => $shareFile,
                    'jti' => $jti,
                    'file_id' => (string)$file['id'],
                    'uid' => $viewerUid ?? '',
                    'name' => $name,
                    'size' => $size,
                    'speed' => max(1024, (int)$prep['speed']),
                    'flag' => (int)($prep['speed_flag'] ?? -1),
                    'lo' => 0,
                    'hi' => 0,
                    'granted' => 0,
                    'max_bytes' => $size,
                    'renew' => 0,
                    'max_renew' => self::maxRenewFor($size),
                    'bind' => self::bindFingerprint(),
                    'exp' => time() + self::TICKET_TTL,
                ];
                $ticket = self::issueTicket($payload);
                self::initProgress($jti, self::TICKET_TTL);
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
                    $storedPwd = (string)($existing['pwd'] ?? 'null');
                    if ($storedPwd !== '' && $storedPwd !== 'null' && !hash_equals($storedPwd, $pwd)) {
                        return ['status' => 404, 'json' => ['success' => false, 'message' => 'File not found.']];
                    }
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
                $issueError = self::checkIssueLimit($viewerUid);
                if ($issueError !== null) {
                    return $issueError;
                }
                $fileRow = $prep['file'];
                $size = (int)$prep['size'];
                $name = (string)$prep['name'];
                $jti = bin2hex(random_bytes(8));
                $payload = [
                    'v' => self::TICKET_VERSION,
                    'source' => 'file',
                    'jti' => $jti,
                    'file_id' => (string)$fileRow['id'],
                    'uid' => $viewerUid ?? '',
                    'name' => $name,
                    'size' => $size,
                    'speed' => max(1024, (int)$prep['speed']),
                    'flag' => (int)($prep['speed_flag'] ?? -1),
                    'lo' => 0,
                    'hi' => 0,
                    'granted' => 0,
                    'max_bytes' => $size,
                    'renew' => 0,
                    'max_renew' => self::maxRenewFor($size),
                    'bind' => self::bindFingerprint(),
                    'exp' => time() + self::TICKET_TTL,
                ];
                $ticket = self::issueTicket($payload);
                self::initProgress($jti, self::TICKET_TTL);
            }
        }

        $payload = is_array($payload) ? $payload : [];
        $offset = (int)($params['offset'] ?? 0);
        if ($offset < 0 || $offset > $size) {
            return ['status' => 416, 'json' => ['success' => false, 'message' => 'offset 越界', 'size' => $size]];
        }
        // D4/R3：offset 必须衔接票据 already-authorized 上界，拒绝随机区间抓取。
        $hi = (int)($payload['hi'] ?? -1);
        if ($hi >= 0 && $offset !== $hi) {
            return ['status' => 409, 'json' => ['success' => false, 'message' => '租约区间不连续', 'expected' => $hi]];
        }
        $maxBytes = (int)($payload['max_bytes'] ?? $size);
        $granted = max(0, (int)($payload['granted'] ?? 0));
        $cap = $maxBytes > 0 ? min($size, $maxBytes) : $size;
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
            'eof' => $offset >= $cap,
        ];
        if ($offset >= $cap) {
            return ['status' => 200, 'json' => $base];
        }
        $unlimited = ((int)($payload['flag'] ?? -1) === 0);
        $limit = max(1024, (int)($payload['speed'] ?? 1024));
        $remaining = $cap - $offset;
        if ($unlimited) {
            $burst = min($remaining, self::MAX_LEASE_BYTES);
            $desired = $burst;
            $minGrant = 1;
            $bucketKey = '';
            $base['unlimited'] = true;
        } else {
            $burst = max(65536, min(self::MAX_LEASE_BYTES, $limit * 2));
            $desired = min($remaining, $burst);
            // 每次至少发放约 1 秒速率对应的字节（上限 burst），降低慢速档位下的控制面请求数
            $minGrant = min($desired, max(16384, (int)ceil($limit)));
            // D3/R12：桶锚在主体+文件，换票不再换桶。
            $bucketKey = self::bucketKey($payload, $viewerUid);
            $base['limit_bps'] = $limit;
        }
        $consumed = self::consumeLeaseGrant(
            self::progressKey((string)($payload['jti'] ?? '')),
            $bucketKey,
            $limit,
            $burst,
            $desired,
            $minGrant,
            $offset,
            $unlimited,
            (int)floor(microtime(true) * 1000),
            7200
        );
        if (!empty($consumed['unavailable'])) {
            return ['status' => 503, 'json' => ['success' => false, 'message' => '下载服务暂时不可用，请稍后重试']];
        }
        if ($consumed['conflict']) {
            return ['status' => 409, 'json' => ['success' => false, 'message' => '租约区间不连续', 'expected' => $hi]];
        }
        $grant = (int)$consumed['grant'];
        $waitMs = (int)$consumed['wait_ms'];
        $grant = max(0, min($grant, $remaining, max(0, $cap - $granted)));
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
        // 授权成功后原地推进票据：hi 单调前进、累计配额递增、有效期滑动顺延。
        $payload['lo'] = $start;
        $payload['hi'] = $end + 1;
        $payload['granted'] = $granted + $grant;
        $payload['renew'] = (int)($payload['renew'] ?? 0) + 1;
        $payload['exp'] = time() + self::TICKET_TTL;
        $base['ticket'] = self::issueTicket($payload);
        $base['hi'] = $end + 1;
        $base['granted'] = $payload['granted'];
        $base['leases'] = [[
            'offset' => $start,
            'end' => $end,
            'bytes' => $end - $start + 1,
            'range' => 'bytes=' . $start . '-' . $end,
            'url' => $url,
            'expires_at' => time() + self::URL_TTL,
        ]];
        $base['eof'] = ($end + 1) >= $cap;
        AuditService::record(
            'lease_grant',
            'file',
            (string)($payload['file_id'] ?? ''),
            $viewerUid,
            'off=' . $start . ' len=' . $grant . ' jti=' . (string)($payload['jti'] ?? '')
                . ' src=' . (string)($payload['source'] ?? 'file') . ' renew=' . (int)$payload['renew']
        );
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
        $ticketUid = (string)($payload['uid'] ?? '');
        if (!ShareService::linkAccessAllowed($row, $ticketUid !== '' ? $ticketUid : null)) {
            return ['status' => 403, 'json' => ['success' => false, 'message' => '该分享仅向已登录用户开放']];
        }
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

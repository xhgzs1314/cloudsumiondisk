<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\RedisClient;

/**
 * 第五轮：上传会话原子状态机（Redis Lua）
 *
 * 目的：修复原 JSON 会话“读-改-写”在并发分片下丢 parts / 重复 complete / 乱序失败的问题。
 * 所有状态迁移在 Redis 单线程内原子完成：
 *  - registerPart：登记分片区间与 ETag，校验重叠/幂等；当且仅当覆盖字节数 == 文件总大小时
 *    由一个请求原子 claim（state=completing），其余并发请求只返回 ok/in_progress。
 *  - claimDirect：直传完成接口的原子抢占，防止重复 CompleteMultipartUpload / 重复落库。
 *  - resetCompleting：分片缺失等可恢复错误时释放 completing 状态。
 */
final class UploadSessionStore
{
    public const TTL = 86400;

    private const REGISTER_PART_LUA = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then return {'missing', ''} end
local ok, s = pcall(cjson.decode, raw)
if not ok or type(s) ~= 'table' then return {'invalid', ''} end
local pn = tostring(ARGV[1])
local startb = tonumber(ARGV[2])
local endb = tonumber(ARGV[3])
local size = tonumber(ARGV[4])
local etag = tostring(ARGV[5])
local now = tonumber(ARGV[6])
local ttl = tonumber(ARGV[7])
local total = tonumber(s.total)
if total == nil or startb == nil or endb == nil or size == nil then return {'invalid', ''} end
if startb < 0 or endb < startb or endb >= total or size ~= (endb - startb + 1) then return {'invalid', ''} end
if type(s.parts) ~= 'table' then s.parts = {} end
local pkey = 'p' .. pn
if s.parts[pkey] ~= nil then
  local ex = s.parts[pkey]
  if tonumber(ex.start_byte) == startb and tonumber(ex.end_byte) == endb and tostring(ex.etag) == etag and tonumber(ex.size) == size then
    return {'duplicate', cjson.encode(s)}
  end
  return {'conflict', ''}
end
local covered = size
for k, p in pairs(s.parts) do
  local ps = tonumber(p.start_byte)
  local pe = tonumber(p.end_byte)
  if ps == nil or pe == nil then return {'invalid', ''} end
  if not (endb < ps or startb > pe) then return {'overlap', ''} end
  covered = covered + tonumber(p.size)
end
if covered > total then return {'invalid', ''} end
s.parts[pkey] = {number = tonumber(pn), start_byte = startb, end_byte = endb, size = size, etag = etag}
s.updated_at = now
local claimed = 0
if covered == total then
  if s.state == nil or s.state == 'active' then
    s.state = 'completing'
    claimed = 1
  else
    claimed = 2
  end
end
local encoded = cjson.encode(s)
redis.call('SETEX', KEYS[1], ttl, encoded)
if claimed == 1 then return {'claimed', encoded} end
if claimed == 2 then return {'in_progress', encoded} end
return {'ok', encoded}
LUA;

    private const CLAIM_DIRECT_LUA = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then return {'missing', ''} end
local ok, s = pcall(cjson.decode, raw)
if not ok or type(s) ~= 'table' then return {'invalid', ''} end
if tostring(s.uid) ~= tostring(ARGV[1]) then return {'identity', ''} end
if s.mode ~= nil and s.mode ~= 'direct' then return {'mode', ''} end
if s.state == 'completing' then return {'in_progress', ''} end
if s.state == 'done' then return {'done', ''} end
s.state = 'completing'
local encoded = cjson.encode(s)
redis.call('SETEX', KEYS[1], tonumber(ARGV[2]), encoded)
return {'claimed', encoded}
LUA;

    private const RESET_COMPLETING_LUA = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then return 0 end
local ok, s = pcall(cjson.decode, raw)
if not ok or type(s) ~= 'table' then return 0 end
if s.state == 'completing' then
  s.state = 'active'
  redis.call('SETEX', KEYS[1], tonumber(ARGV[1]), cjson.encode(s))
  return 1
end
return 0
LUA;

    private const RELEASE_LOCK_LUA = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
  return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    public static function key(string $uploadKey): string
    {
        return 'csd:upload:' . hash('sha256', $uploadKey);
    }

    public static function lockKey(string $uploadKey): string
    {
        return 'csd:upload:lock:' . hash('sha256', $uploadKey);
    }

    public static function get(\Redis $redis, string $uploadKey): ?array
    {
        $raw = $redis->get(self::key($uploadKey));
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $session = json_decode($raw, true);
        return is_array($session) ? $session : null;
    }

    /** @param array<string,mixed> $session */
    public static function put(\Redis $redis, array $session, int $ttl = self::TTL): bool
    {
        $uploadKey = (string)($session['upload_key'] ?? '');
        if ($uploadKey === '') {
            return false;
        }
        return (bool)$redis->setex(self::key($uploadKey), $ttl, (string)json_encode($session, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<string,mixed> $session */
    public static function delete(\Redis $redis, string $uploadKey): void
    {
        $redis->del(self::key($uploadKey));
    }

    public static function acquireInitLock(\Redis $redis, string $uploadKey, string $token, int $ttl = 15): bool
    {
        return (bool)$redis->set(self::lockKey($uploadKey), $token, ['nx', 'ex' => $ttl]);
    }

    public static function releaseInitLock(\Redis $redis, string $uploadKey, string $token): void
    {
        try {
            $redis->eval(self::RELEASE_LOCK_LUA, [self::lockKey($uploadKey), $token], 1);
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /**
     * 原子登记一个上传分片。
     * @return array{status:string,session:?array} status: claimed|ok|in_progress|duplicate|missing|invalid|overlap|conflict
     */
    public static function registerPart(
        \Redis $redis,
        string $uploadKey,
        int $partNumber,
        int $start,
        int $end,
        string $etag,
        int $size,
        int $ttl = self::TTL
    ): array {
        $result = $redis->eval(self::REGISTER_PART_LUA, [
            self::key($uploadKey),
            (string)$partNumber,
            (string)$start,
            (string)$end,
            (string)$size,
            $etag,
            (string)time(),
            (string)$ttl,
        ], 1);
        if (!is_array($result) || !isset($result[0])) {
            return ['status' => 'invalid', 'session' => null];
        }
        $status = (string)$result[0];
        $session = null;
        if (isset($result[1]) && is_string($result[1]) && $result[1] !== '') {
            $decoded = json_decode($result[1], true);
            if (is_array($decoded)) {
                $session = $decoded;
            }
        }
        return ['status' => $status, 'session' => $session];
    }

    /**
     * 直传完成原子抢占。
     * @return array{status:string,session:?array} status: claimed|in_progress|missing|invalid|identity|mode|done
     */
    public static function claimDirect(\Redis $redis, string $uploadKey, string $uid, int $ttl = self::TTL): array
    {
        $result = $redis->eval(self::CLAIM_DIRECT_LUA, [self::key($uploadKey), $uid, (string)$ttl], 1);
        if (!is_array($result) || !isset($result[0])) {
            return ['status' => 'invalid', 'session' => null];
        }
        $session = null;
        if (isset($result[1]) && is_string($result[1]) && $result[1] !== '') {
            $decoded = json_decode($result[1], true);
            if (is_array($decoded)) {
                $session = $decoded;
            }
        }
        return ['status' => (string)$result[0], 'session' => $session];
    }

    public static function resetCompleting(\Redis $redis, string $uploadKey, int $ttl = self::TTL): bool
    {
        return (bool)$redis->eval(self::RESET_COMPLETING_LUA, [self::key($uploadKey), (string)$ttl], 1);
    }

    /**
     * 将会话中的 parts map 规范化为 S3 CompleteMultipartUpload 需要的列表。
     * @param array<string,mixed> $session
     * @return array<int,array{PartNumber:int,ETag:string}>
     */
    public static function partsForComplete(array $session): array
    {
        $parts = $session['parts'] ?? [];
        $out = [];
        if (is_array($parts)) {
            foreach ($parts as $key => $part) {
                if (!is_array($part)) {
                    continue;
                }
                $pn = (int)($part['number'] ?? $part['part_number'] ?? $part['PartNumber'] ?? 0);
                if ($pn <= 0 && is_string($key) && str_starts_with($key, 'p')) {
                    $pn = (int)substr($key, 1);
                }
                if ($pn <= 0) {
                    continue;
                }
                $out[$pn] = [
                    'PartNumber' => $pn,
                    'ETag' => (string)($part['etag'] ?? $part['ETag'] ?? ''),
                ];
            }
        }
        ksort($out);
        return array_values(array_filter($out, static fn ($p) => $p['ETag'] !== ''));
    }
}

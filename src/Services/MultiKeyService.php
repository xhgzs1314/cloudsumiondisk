<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\FileRepository;
use App\Repositories\MultiKeyRepository;
use App\Support\Crypto;
use App\Support\Logger;
use App\Support\MultiKeyCrypto;
use App\Support\RateLimiter;
use App\Support\RedisClient;
use App\Support\Security;

/**
 * 多匙（MultiKey）V1 业务编排（K-04/K-06，MK-SPEC §5.3/§5.5/§5.9）
 *
 * 验证式顺序（短路即失败）：
 *  1 查 mk_policies（file_id + kid_a + kid_b + status=1）
 *  2 验 P_B（仅 pk_b 独立验 B_token，不依赖 A 半任何材料）
 *  3 验 P_A（仅 pk_a 验 A_attest + 撤销记录）
 *  4 验现场一次性合成 proof（用 A_attest.pk_c 验 sig，核对 n/S/cert_id/时间窗）
 *  5 独立重算 feat（防绕过公开算法族）
 *  6 Redis Lua 原子核销 challenge 与 B_token（GET+DEL，重复/过期 409）
 *  7 弱绑定不一致只记 mk_anomaly、继续放行
 *  8 成功后调用既有 DownloadLeaseService::handle 取得租约首包（不复制其逻辑）
 *
 * 硬约束：sk_A/sk_c 不在服务端；主应用不接触 sk_B；见证服务或 Redis 不可达时
 * 受控 503，绝不降级免验证、绝不由主应用本地兜底签发 B_token。
 */
final class MultiKeyService
{
    public const CHALLENGE_TTL = 60;
    public const CHALLENGE_LIMIT = 300;
    public const BTOKEN_LIMIT = 120;
    public const AUTH_LIMIT = 120;

    public const MSG_INVALID = '接入凭证未通过验证';
    public const MSG_UNAVAILABLE = '接入凭证已不可用';
    public const MSG_EXPIRED = '接入验证已过期，请重试';
    public const MSG_RATE = '接入请求过于频繁，请稍后再试';
    public const MSG_SERVICE = '接入服务暂时不可用，请稍后再试';

    private const CONSUME_LUA = <<<'LUA'
local ch = redis.call('GET', KEYS[1])
local bt = redis.call('GET', KEYS[2])
if (not ch) or (not bt) then
  return nil
end
redis.call('DEL', KEYS[1])
redis.call('DEL', KEYS[2])
return ch
LUA;

    /** @return array{status:int,json:array<string,mixed>} */
    private static function fail(int $status, string $message): array
    {
        return ['status' => $status, 'json' => ['success' => false, 'message' => $message]];
    }

    private static function identity(?string $viewerUid): string
    {
        return (string)($viewerUid ?? '') . '|' . Security::clientIp();
    }

    private static function auditFail(string $targetId, ?string $viewerUid, string $reason): void
    {
        AuditService::record('mk_auth_fail', 'file', $targetId, $viewerUid, 'reason=' . $reason);
    }

    private static function challengeKey(string $n): string
    {
        return 'csd:mk:ch:' . hash('sha256', $n);
    }

    private static function btokenKey(array $bToken): string
    {
        return 'csd:mk:bt:' . hash('sha256', (string)($bToken['sig_b'] ?? ''));
    }

    /**
     * 签发 challenge 并向独立见证签名服务取 B_token。
     * @return array{status:int,json:array<string,mixed>}
     */
    public static function issueChallenge(string $fileId, string $ch, string $pkCRaw, ?string $viewerUid = null): array
    {
        $fileId = trim($fileId);
        $ch = trim($ch);
        if ($fileId === '' || $ch === '' || mb_strlen($ch, 'UTF-8') > 128 || strlen($pkCRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return self::fail(401, self::MSG_INVALID);
        }
        $identity = self::identity($viewerUid);
        if (!RateLimiter::allow('mk_challenge', $identity, self::CHALLENGE_LIMIT, 60)
            || !RateLimiter::allow('mk_btoken', $identity, self::BTOKEN_LIMIT, 60)) {
            return self::fail(429, self::MSG_RATE);
        }
        $fileRow = (new FileRepository())->findById($fileId);
        if ($fileRow === null) {
            return self::fail(401, self::MSG_INVALID);
        }
        $repo = new MultiKeyRepository();
        $policy = $repo->activeByFile($fileId);
        if ($policy === null) {
            return self::fail($repo->hasDisabledPolicy($fileId) ? 403 : 401, $repo->hasDisabledPolicy($fileId) ? self::MSG_UNAVAILABLE : self::MSG_INVALID);
        }
        $pkARaw = MultiKeyCrypto::b64urlDecode((string)$policy['pk_a']);
        $pkBRaw = MultiKeyCrypto::b64urlDecode((string)$policy['pk_b']);
        if ($pkARaw === null || strlen($pkARaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $pkBRaw === null || strlen($pkBRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return self::fail(401, self::MSG_INVALID);
        }
        $kidA = (string)$policy['kid_a'];
        $kidB = (string)$policy['kid_b'];
        if (!hash_equals(MultiKeyCrypto::kidOf($pkARaw, 'A'), $kidA)
            || !hash_equals(MultiKeyCrypto::kidOf($pkBRaw, 'B'), $kidB)) {
            return self::fail(401, self::MSG_INVALID);
        }

        $n = MultiKeyCrypto::b64urlEncode(random_bytes(32));
        $S = MultiKeyCrypto::sessionDigest($fileId, $ch, $n, $pkCRaw);
        $now = time();
        try {
            $bToken = MultiKeyWitnessClient::issueBToken($fileId, $ch, $n, $S);
        } catch (MultiKeyUnavailableException $e) {
            return self::fail(503, self::MSG_SERVICE);
        } catch (\Throwable $e) {
            Logger::error('multi-key btoken issue failed: ' . $e->getMessage());
            return self::fail(503, self::MSG_SERVICE);
        }
        if (!MultiKeyCrypto::verifyBToken($bToken, $pkBRaw, $kidB, $fileId, $ch, $n, $S)) {
            Logger::error('multi-key witness returned unverifiable btoken', ['file_id' => $fileId]);
            return self::fail(503, self::MSG_SERVICE);
        }

        $record = [
            'kid_a' => $kidA,
            'kid_b' => $kidB,
            'file_id' => $fileId,
            'ch' => $ch,
            'pk_c' => MultiKeyCrypto::b64urlEncode($pkCRaw),
            'S' => $S,
            'n' => $n,
            'exp' => (int)($bToken['exp'] ?? ($now + self::CHALLENGE_TTL)),
            'ts' => $now,
        ];
        $recordJson = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($recordJson)) {
            return self::fail(401, self::MSG_INVALID);
        }
        try {
            $redis = RedisClient::connection();
            $redis->setex(self::challengeKey($n), self::CHALLENGE_TTL, $recordJson);
            $redis->setex(self::btokenKey($bToken), self::CHALLENGE_TTL, self::challengeKey($n));
        } catch (\Throwable $e) {
            Logger::error('multi-key challenge store failed: ' . $e->getMessage());
            return self::fail(503, self::MSG_SERVICE);
        }

        AuditService::record(
            'mk_challenge',
            'file',
            $fileId,
            $viewerUid,
            'kid_a=' . $kidA . ' ch=' . $ch . ' n=' . substr(hash('sha256', $n), 0, 12)
        );
        AuditService::record(
            'mk_btoken',
            'file',
            $fileId,
            $viewerUid,
            'kid_b=' . $kidB . ' ch=' . $ch . ' exp=' . (int)$record['exp']
        );

        $algo = MultiKeyCrypto::deriveAlgo($pkARaw, $fileId, $kidA);
        return [
            'status' => 200,
            'json' => [
                'success' => true,
                'challenge' => $n,
                'kid_a' => $kidA,
                'kid_b' => $kidB,
                'pk_a' => (string)$policy['pk_a'],
                'family' => (string)$algo['family'],
                'algo' => [
                    'featureScheme' => (int)$algo['featureScheme'],
                    'offsetModulus' => (int)$algo['offsetModulus'],
                    'offsetStride' => (int)$algo['offsetStride'],
                    'complexity' => (int)$algo['complexity'],
                ],
                'S' => $S,
                'B_token' => $bToken,
                'expires_at' => (int)$record['exp'],
                'server_time' => $now,
                'ttl' => self::CHALLENGE_TTL,
            ],
        ];
    }

    /**
     * 现场合成 proof 验证 → 取得与现有租约首包同构的结果。
     * @param array<string,mixed> $body
     * @return array{status:int,json:array<string,mixed>}
     */
    public static function authenticate(array $body, ?string $viewerUid = null): array
    {
        if (!RateLimiter::allow('mk_auth', self::identity($viewerUid), self::AUTH_LIMIT, 60)) {
            return self::fail(429, self::MSG_RATE);
        }
        $f = trim((string)($body['f'] ?? ''));
        $ch = trim((string)($body['ch'] ?? ''));
        $n = trim((string)($body['challenge'] ?? ''));
        $bToken = $body['B_token'] ?? null;
        $cert = $body['cert'] ?? null;
        $proof = $body['proof'] ?? null;
        if ($f === '' || $ch === '' || $n === '' || mb_strlen($ch, 'UTF-8') > 128
            || !is_array($bToken) || !is_array($cert) || !is_array($proof)) {
            return self::fail(401, self::MSG_INVALID);
        }
        $fileId = Crypto::decodeId($f);
        if ($fileId === '') {
            self::auditFail('', $viewerUid, 'bad_file_ref');
            return self::fail(401, self::MSG_INVALID);
        }
        $fileRow = (new FileRepository())->findById($fileId);
        if ($fileRow === null) {
            self::auditFail($fileId, $viewerUid, 'file_missing');
            return self::fail(401, self::MSG_INVALID);
        }
        $kidA = is_string($proof['kid_a'] ?? null) ? (string)$proof['kid_a'] : '';
        $kidB = is_string($proof['kid_b'] ?? null) ? (string)$proof['kid_b'] : '';
        if ($kidA === '' || $kidB === '') {
            self::auditFail($fileId, $viewerUid, 'missing_kid');
            return self::fail(401, self::MSG_INVALID);
        }

        // 1. 查策略（file_id + kid_a + kid_b + status=1）
        $repo = new MultiKeyRepository();
        $policy = $repo->activePolicy($fileId, $kidA, $kidB);
        if ($policy === null) {
            // 仅当该文件完全没有启用中的策略且存在历史停用行时判 403（策略停用）；
            // 存在启用策略但 kid 不匹配属于互谓/验签失败，统一 401。
            $disabled = $repo->activeByFile($fileId) === null && $repo->hasDisabledPolicy($fileId);
            self::auditFail($fileId, $viewerUid, $disabled ? 'policy_disabled' : 'policy_missing');
            return $disabled ? self::fail(403, self::MSG_UNAVAILABLE) : self::fail(401, self::MSG_INVALID);
        }
        $pkARaw = MultiKeyCrypto::b64urlDecode((string)$policy['pk_a']);
        $pkBRaw = MultiKeyCrypto::b64urlDecode((string)$policy['pk_b']);
        if ($pkARaw === null || strlen($pkARaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $pkBRaw === null || strlen($pkBRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !hash_equals(MultiKeyCrypto::kidOf($pkARaw, 'A'), $kidA)
            || !hash_equals(MultiKeyCrypto::kidOf($pkBRaw, 'B'), $kidB)) {
            self::auditFail($fileId, $viewerUid, 'policy_corrupt');
            return self::fail(401, self::MSG_INVALID);
        }

        // 2. 验 P_B（独立根 pk_b；不依赖 A 半任何材料）
        $S = is_string($bToken['S'] ?? null) ? (string)$bToken['S'] : '';
        if ($S === '' || !MultiKeyCrypto::verifyBToken($bToken, $pkBRaw, $kidB, $fileId, $ch, $n, $S)) {
            self::auditFail($fileId, $viewerUid, 'p_b');
            return self::fail(401, self::MSG_INVALID);
        }

        // 3. 验 P_A（规则根 pk_a：证书 + 规则位码 + 撤销记录）
        $pkCB64 = is_string($cert['pk_c'] ?? null) ? (string)$cert['pk_c'] : '';
        $pkCRaw = MultiKeyCrypto::b64urlDecode($pkCB64);
        if ($pkCRaw === null || strlen($pkCRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            self::auditFail($fileId, $viewerUid, 'cert_pk_c');
            return self::fail(401, self::MSG_INVALID);
        }
        if (!MultiKeyCrypto::verifyAAttest($cert, $pkARaw, $kidA, $fileId, $ch)) {
            self::auditFail($fileId, $viewerUid, 'p_a');
            return self::fail(401, self::MSG_INVALID);
        }
        $expectedS = MultiKeyCrypto::sessionDigest($fileId, $ch, $n, $pkCRaw);
        if (!hash_equals($expectedS, $S)) {
            self::auditFail($fileId, $viewerUid, 's_mismatch');
            return self::fail(401, self::MSG_INVALID);
        }
        $certId = MultiKeyCrypto::certId($cert);
        if ($repo->isRevoked($kidA, $certId) || $repo->isChannelRevoked($kidA, $ch)) {
            self::auditFail($fileId, $viewerUid, 'revoked');
            return self::fail(403, self::MSG_UNAVAILABLE);
        }
        $caveats = $cert['caveats'] ?? [];
        if (is_array($caveats) && (int)($caveats['max_bytes'] ?? 0) > 0) {
            $fileBytes = (int)round((float)($fileRow['sizes'] ?? 0) * 1048576);
            if ($fileBytes > (int)$caveats['max_bytes']) {
                self::auditFail($fileId, $viewerUid, 'caveat_max_bytes');
                return self::fail(403, self::MSG_UNAVAILABLE);
            }
        }

        // 4. 验现场一次性合成 proof（互谓交叉锁定）
        $proofCrossOk = is_string($proof['kid_a'] ?? null) && hash_equals($kidA, (string)$proof['kid_a'])
            && is_string($proof['kid_b'] ?? null) && hash_equals($kidB, (string)$proof['kid_b'])
            && is_string($proof['file_id'] ?? null) && hash_equals($fileId, (string)$proof['file_id'])
            && is_string($proof['ch'] ?? null) && hash_equals($ch, (string)$proof['ch']);
        if (!$proofCrossOk || !MultiKeyCrypto::verifyProof($proof, $cert, $n, $S, $certId)) {
            self::auditFail($fileId, $viewerUid, 'proof');
            return self::fail(401, self::MSG_INVALID);
        }

        // 5. A 半规则重算 feat（独立重算 + hash_equals）
        $algo = MultiKeyCrypto::deriveAlgo($pkARaw, $fileId, $kidA);
        $expectedFeat = MultiKeyCrypto::feature(
            (int)$algo['featureScheme'],
            $algo,
            $n,
            $pkARaw,
            $ch,
            (int)($proof['ts'] ?? 0)
        );
        if (!hash_equals($expectedFeat, (string)($proof['feat'] ?? ''))) {
            self::auditFail($fileId, $viewerUid, 'feat');
            return self::fail(401, self::MSG_INVALID);
        }

        // 6. Redis Lua 原子核销 challenge + B_token
        try {
            $redis = RedisClient::connection();
            $recordRaw = $redis->eval(
                self::CONSUME_LUA,
                [self::challengeKey($n), self::btokenKey($bToken)],
                2
            );
        } catch (\Throwable $e) {
            Logger::error('multi-key consume failed: ' . $e->getMessage());
            return self::fail(503, self::MSG_SERVICE);
        }
        if (!is_string($recordRaw) || $recordRaw === '') {
            self::auditFail($fileId, $viewerUid, 'challenge_expired');
            return self::fail(409, self::MSG_EXPIRED);
        }
        $record = json_decode($recordRaw, true);
        $recordOk = is_array($record)
            && hash_equals((string)($record['file_id'] ?? ''), $fileId)
            && hash_equals((string)($record['ch'] ?? ''), $ch)
            && hash_equals((string)($record['kid_a'] ?? ''), $kidA)
            && hash_equals((string)($record['kid_b'] ?? ''), $kidB)
            && hash_equals((string)($record['pk_c'] ?? ''), MultiKeyCrypto::b64urlEncode($pkCRaw))
            && hash_equals((string)($record['S'] ?? ''), $S)
            && hash_equals((string)($record['n'] ?? ''), $n)
            && (int)($record['exp'] ?? 0) >= time();
        if (!$recordOk) {
            self::auditFail($fileId, $viewerUid, 'record_mismatch');
            return self::fail(401, self::MSG_INVALID);
        }

        // 7. 弱绑定不一致只记异常、继续放行（移动网络换 IP 不误杀）
        if (is_array($caveats)) {
            $weakIp = (string)($caveats['weak_ip'] ?? '');
            $weakUa = (string)($caveats['weak_ua'] ?? '');
            if ($weakIp !== '' || $weakUa !== '') {
                $fp = DownloadLeaseService::bindFingerprint();
                if (($weakIp !== '' && !hash_equals($weakIp, $fp['ip']))
                    || ($weakUa !== '' && !hash_equals($weakUa, $fp['ua']))) {
                    AuditService::record(
                        'mk_anomaly',
                        'file',
                        $fileId,
                        $viewerUid,
                        'kind=weak_bind ch=' . $ch . ' cert=' . substr($certId, 0, 12)
                    );
                }
            }
        }

        AuditService::record(
            'mk_auth_ok',
            'file',
            $fileId,
            $viewerUid,
            'kid_a=' . $kidA . ' kid_b=' . $kidB . ' ch=' . $ch . ' cert=' . substr($certId, 0, 16)
        );

        // 8. 调用既有下载链路（不复制其逻辑）：首包结构与现有租约首次签发一致
        $pwd = isset($body['pwd']) && is_scalar($body['pwd']) ? (string)$body['pwd'] : '';
        $params = ['id' => Crypto::encodeId($fileId)];
        if ($pwd !== '') {
            $params['pwd'] = $pwd;
        }
        try {
            return DownloadLeaseService::handle($params, $viewerUid);
        } catch (\Throwable $e) {
            Logger::error('multi-key lease handoff failed: ' . $e->getMessage());
            return self::fail(503, self::MSG_SERVICE);
        }
    }

    /**
     * 前台配置/轮换双公钥（硬切换：同事务旧行置 0 + 新行插入；归属取服务端 uid）。
     * @return array{status:int,json:array<string,mixed>}
     */
    public static function rotatePolicy(string $fileId, string $ownerUid, string $pkAB64, string $pkBB64): array
    {
        $fileRow = (new FileRepository())->findOwned($ownerUid, $fileId);
        if ($fileRow === null) {
            return ['status' => 404, 'json' => ['success' => false, 'message' => '文件不存在或无权操作']];
        }
        $pkARaw = MultiKeyCrypto::b64urlDecode($pkAB64);
        $pkBRaw = MultiKeyCrypto::b64urlDecode($pkBB64);
        if ($pkARaw === null || strlen($pkARaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $pkBRaw === null || strlen($pkBRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return ['status' => 400, 'json' => ['success' => false, 'message' => '公钥格式不正确，请填写 base64url 编码的 32 字节 Ed25519 公钥']];
        }
        $pkANorm = MultiKeyCrypto::b64urlEncode($pkARaw);
        $pkBNorm = MultiKeyCrypto::b64urlEncode($pkBRaw);
        if (hash_equals($pkANorm, $pkBNorm)) {
            return ['status' => 400, 'json' => ['success' => false, 'message' => 'A 半规则根公钥与 B 半见证根公钥不能相同']];
        }
        $kidA = MultiKeyCrypto::kidOf($pkARaw, 'A');
        $kidB = MultiKeyCrypto::kidOf($pkBRaw, 'B');
        $algo = MultiKeyCrypto::deriveAlgo($pkARaw, $fileId, $kidA);
        $repo = new MultiKeyRepository();
        $id = $repo->rotate($fileId, $ownerUid, $kidA, $kidB, $pkANorm, $pkBNorm, (string)$algo['family']);
        AuditService::record(
            'mk_rotate',
            'file',
            $fileId,
            $ownerUid,
            'op=rotate id=' . $id . ' kid_a=' . $kidA . ' kid_b=' . $kidB . ' family=' . (string)$algo['family']
        );
        return [
            'status' => 200,
            'json' => [
                'success' => true,
                'message' => '接入策略已保存，旧凭据已全部失效',
                'policy' => self::policyView($repo->activeByFile($fileId)),
            ],
        ];
    }

    /** @return array{status:int,json:array<string,mixed>} */
    public static function disablePolicy(string $fileId, string $ownerUid): array
    {
        $fileRow = (new FileRepository())->findOwned($ownerUid, $fileId);
        if ($fileRow === null) {
            return ['status' => 404, 'json' => ['success' => false, 'message' => '文件不存在或无权操作']];
        }
        $ok = (new MultiKeyRepository())->disable($fileId, $ownerUid);
        AuditService::record('mk_rotate', 'file', $fileId, $ownerUid, 'op=disable ok=' . ($ok ? '1' : '0'));
        if (!$ok) {
            return ['status' => 404, 'json' => ['success' => false, 'message' => '该文件当前没有启用中的接入策略']];
        }
        return ['status' => 200, 'json' => ['success' => true, 'message' => '接入策略已停用']];
    }

    /**
     * 撤销渠道证书：按 (kid_a, cert_id) 或 (kid_a, channel_id) 生效，只影响该渠道。
     * @return array{status:int,json:array<string,mixed>}
     */
    public static function revokeCert(
        string $ownerUid,
        string $kidA,
        string $certId = '',
        string $channelId = '',
        string $reason = ''
    ): array {
        $kidA = trim($kidA);
        $certId = trim($certId);
        $channelId = trim($channelId);
        if ($kidA === '' || !preg_match('/^[0-9a-f]{8}$/', $kidA)) {
            return ['status' => 400, 'json' => ['success' => false, 'message' => '规则根标识格式不正确']];
        }
        if ($certId === '' && $channelId === '') {
            return ['status' => 400, 'json' => ['success' => false, 'message' => '请提供渠道证书编号或渠道标识']];
        }
        if ($certId !== '' && !preg_match('/^[0-9a-f]{64}$/', $certId)) {
            return ['status' => 400, 'json' => ['success' => false, 'message' => '渠道证书编号格式不正确']];
        }
        if (mb_strlen($channelId, 'UTF-8') > 128) {
            return ['status' => 400, 'json' => ['success' => false, 'message' => '渠道标识过长']];
        }
        $repo = new MultiKeyRepository();
        if (!$repo->ownerHasKidA($ownerUid, $kidA)) {
            return ['status' => 403, 'json' => ['success' => false, 'message' => '无权撤销该规则根下的渠道']];
        }
        $storeCertId = $certId !== ''
            ? $certId
            : hash('sha256', 'channel|' . $kidA . '|' . $channelId);
        $repo->revoke($kidA, $storeCertId, $channelId, $reason);
        AuditService::record(
            'mk_revoke',
            'policy',
            $kidA,
            $ownerUid,
            'cert=' . substr($storeCertId, 0, 16) . ' ch=' . $channelId . ' reason=' . $reason
        );
        return ['status' => 200, 'json' => ['success' => true, 'message' => '渠道证书已撤销']];
    }

    /**
     * 展示用策略视图（不含任何私钥材料，仅公钥与元信息）。
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    public static function policyView(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        return [
            'file_id' => (string)$row['file_id'],
            'kid_a' => (string)$row['kid_a'],
            'kid_b' => (string)$row['kid_b'],
            'pk_a' => (string)$row['pk_a'],
            'pk_b' => (string)$row['pk_b'],
            'family' => (string)$row['family'],
            'status' => (int)$row['status'],
            'created_at' => (string)$row['created_at'],
            'rotated_at' => $row['rotated_at'] !== null ? (string)$row['rotated_at'] : null,
        ];
    }
}

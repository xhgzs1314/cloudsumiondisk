<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 多匙（MultiKey）V1 纯密码学函数（K-02，MK-SPEC §5.3）
 *
 * 硬约束（不得改写）：
 *  - A 半算法族、衍生位码、feat 全部公开可推导，不构成认证强度，不得当作安全边界；
 *  - 真正阻断离线伪造的是 A/B 双根分离 + B 半现场一次性票据；
 *  - 不得把两半私钥放进同一份产物、同一密钥库或同一进程内存；
 *  - 本类无 IO、无状态，仅做确定性计算与 Ed25519 验签，便于单测与两端逐字节一致。
 *
 * 原语：PHP 内置 sodium 的 Ed25519（sodium_crypto_sign_*），不引入任何新依赖。
 */
final class MultiKeyCrypto
{
    public const BTOKEN_TTL = 60;
    public const PROOF_TS_WINDOW = 300;

    /** base64url（无填充）编码。 */
    public static function b64urlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** base64url 严格解码；非法返回 null。 */
    public static function b64urlDecode(string $text): ?string
    {
        $text = trim($text);
        if ($text === '' || preg_match('/[^A-Za-z0-9_-]/', $text)) {
            return null;
        }
        $padded = strtr($text, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod > 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $raw = base64_decode($padded, true);
        return $raw === false ? null : $raw;
    }

    /**
     * 双根 kid 派生：与 DownloadLeaseService::kidOf() 域分隔不同，且 A/B 前缀互不相同。
     * @param string $domain 'A' 或 'B'
     */
    public static function kidOf(string $pkRaw, string $domain): string
    {
        $tag = strtoupper($domain) === 'B' ? 'B' : 'A';
        return substr(hash('sha256', 'csd-mk-v1-kid' . $tag . '|' . $pkRaw), 0, 8);
    }

    /**
     * A 半算法族派生（公开可推导，不是秘密）。
     * 位码映射（V1 固定）：[0] featureScheme、[1..2] offset 参数、[3] complexity、[4..7] family。
     * @return array{featureScheme:int,offsetModulus:int,offsetStride:int,complexity:int,family:string,rule_bits:string}
     */
    public static function deriveAlgo(string $pkARaw, string $fileId, string $kidA): array
    {
        $seed = hash_hmac('sha256', 'csd-mk-v1-algo|' . $fileId . '|' . $kidA, $pkARaw, true);
        $bytes = array_values(unpack('C*', $seed) ?: []);
        $u16 = (($bytes[1] ?? 0) << 8) | ($bytes[2] ?? 0);
        return [
            'featureScheme' => ((int)($bytes[0] ?? 0)) % 4,
            'offsetModulus' => 31 + ($u16 % 97),
            'offsetStride' => 1 + ($u16 % 13),
            'complexity' => (((int)($bytes[3] ?? 0)) % 4) + 1,
            'family' => bin2hex(substr($seed, 4, 4)),
            'rule_bits' => bin2hex(substr($seed, 8, 8)),
        ];
    }

    /**
     * 互谓锚点 S = sha256(file_id|ch|n|base64url(pk_c))。
     * 客户端按同一公式（pk_c 使用证书内原始 base64url 字符串）现场计算。
     */
    public static function sessionDigest(string $fileId, string $ch, string $n, string $pkCRaw): string
    {
        return hash('sha256', $fileId . '|' . $ch . '|' . $n . '|' . self::b64urlEncode($pkCRaw));
    }

    /**
     * 确定性 canonical JSON：键按字典序递归排序，不转义 Unicode 与斜杠。
     * @param array<string,mixed> $a
     */
    public static function canonical(array $a): string
    {
        $sorted = self::sortKeys($a);
        $json = json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '{}';
    }

    /** @param mixed $value */
    private static function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
        if ($isList) {
            return array_map([self::class, 'sortKeys'], $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = self::sortKeys($v);
        }
        return $value;
    }

    /** 证书摘要 cert_id = sha256(canonical(A_attest 含 sig_a))。 */
    public static function certId(array $cert): string
    {
        return hash('sha256', self::canonical($cert));
    }

    /**
     * A 半公开特征函数（4 种确定性方案，服务端与开发者 SDK 必须逐字节一致）：
     *  0: HMAC(pk_A, base)
     *  1: 先取密码学随机摘要位码偏移 off，再 HMAC(pk_A, base|off=off)
     *  2: HMAC(pk_A, n|base) 取 16 位偏移 off，再以首轮摘要为密钥 HMAC(stride=..|off=..)
     *  3: HMAC(pk_A, base|s=stride) 取 32 位偏移 off，再 HMAC(pk_A, base|off=off)
     * 最后统一做 complexity 轮 HMAC(pk_A, state) 链式加固。
     * @param array<string,mixed> $algo
     */
    public static function feature(int $scheme, array $algo, string $n, string $pkARaw, string $ch, int $ts): string
    {
        $mod = max(1, (int)($algo['offsetModulus'] ?? 1));
        $stride = max(1, (int)($algo['offsetStride'] ?? 1));
        $rounds = max(1, min(4, (int)($algo['complexity'] ?? 1)));
        $scheme = (($scheme % 4) + 4) % 4;
        $base = 'csd-mk-v1-feat|' . $scheme . '|' . $ch . '|' . $n . '|' . $ts
            . '|' . $mod . '|' . $stride . '|' . $rounds;
        switch ($scheme) {
            case 0:
                $state = hash_hmac('sha256', $base, $pkARaw, true);
                break;
            case 1:
                $h = hash_hmac('sha256', $base, $pkARaw, true);
                $off = self::u32be($h, 0) % $mod;
                $state = hash_hmac('sha256', $base . '|off=' . $off, $pkARaw, true);
                break;
            case 2:
                $h = hash_hmac('sha256', $n . '|' . $base, $pkARaw, true);
                $off = self::u16be($h, 0) % $mod;
                $state = hash_hmac('sha256', 'stride=' . $stride . '|off=' . $off, $h, true);
                break;
            default:
                $h = hash_hmac('sha256', $base . '|s=' . $stride, $pkARaw, true);
                $off = self::u32be($h, 0) % $mod;
                $state = hash_hmac('sha256', $base . '|off=' . $off, $pkARaw, true);
                break;
        }
        for ($i = 0; $i < $rounds; $i++) {
            $state = hash_hmac('sha256', $state, $pkARaw, true);
        }
        return bin2hex($state);
    }

    private static function u32be(string $bin, int $offset): int
    {
        $parts = unpack('N', substr($bin, $offset, 4));
        return (int)($parts[1] ?? 0);
    }

    private static function u16be(string $bin, int $offset): int
    {
        $parts = unpack('n', substr($bin, $offset, 2));
        return (int)($parts[1] ?? 0);
    }

    /** Ed25519 签名（返回 64B 原始签名）。 */
    public static function signDetached(string $message, string $secretKey): string
    {
        return sodium_crypto_sign_detached($message, $secretKey);
    }

    /** Ed25519 验签；格式错误一律 false。 */
    public static function verifyDetached(string $message, string $signature, string $publicKey): bool
    {
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 验 P_B：仅用 pk_b 独立验 B_token，不依赖 A 半任何材料。
     * @param array<string,mixed> $bToken
     */
    public static function verifyBToken(
        array $bToken,
        string $pkBRaw,
        string $kidB,
        string $fileId,
        string $ch,
        string $n,
        string $S
    ): bool {
        try {
            if ((int)($bToken['v'] ?? 0) !== 1) {
                return false;
            }
            if (!is_string($bToken['pol_b'] ?? null) || !hash_equals($kidB, (string)$bToken['pol_b'])) {
                return false;
            }
            if (!is_string($bToken['file_id'] ?? null) || !hash_equals($fileId, (string)$bToken['file_id'])) {
                return false;
            }
            if (!is_string($bToken['ch'] ?? null) || !hash_equals($ch, (string)$bToken['ch'])) {
                return false;
            }
            if (!is_string($bToken['n'] ?? null) || !hash_equals($n, (string)$bToken['n'])) {
                return false;
            }
            if (!is_string($bToken['S'] ?? null) || !hash_equals($S, (string)$bToken['S'])) {
                return false;
            }
            $exp = (int)($bToken['exp'] ?? 0);
            if ($exp <= 0 || $exp < time()) {
                return false;
            }
            $sigB64 = $bToken['sig_b'] ?? null;
            if (!is_string($sigB64) || $sigB64 === '') {
                return false;
            }
            $sig = self::b64urlDecode($sigB64);
            if ($sig === null || !hash_equals(self::b64urlEncode($sig), $sigB64)) {
                return false;
            }
            $unsigned = $bToken;
            unset($unsigned['sig_b']);
            return self::verifyDetached(self::canonical($unsigned), $sig, $pkBRaw);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 验 P_A：用 pk_a 验 A_attest 离线预签证书、有效期、能力与 caveat 收窄、rule_bits 绑定。
     * @param array<string,mixed> $cert
     */
    public static function verifyAAttest(
        array $cert,
        string $pkARaw,
        string $kidA,
        string $fileId,
        string $ch
    ): bool {
        try {
            if ((int)($cert['v'] ?? 0) !== 1) {
                return false;
            }
            if (!is_string($cert['pol_a'] ?? null) || !hash_equals($kidA, (string)$cert['pol_a'])) {
                return false;
            }
            if (!is_string($cert['ch'] ?? null) || !hash_equals($ch, (string)$cert['ch'])) {
                return false;
            }
            $pkCB64 = $cert['pk_c'] ?? null;
            if (!is_string($pkCB64)) {
                return false;
            }
            $pkCRaw = self::b64urlDecode($pkCB64);
            if ($pkCRaw === null || strlen($pkCRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || !hash_equals(self::b64urlEncode($pkCRaw), $pkCB64)) {
                return false;
            }
            $cap = $cert['cap'] ?? null;
            if (!is_array($cap) || array_values($cap) !== ['download']) {
                return false;
            }
            $nbf = (int)($cert['nbf'] ?? 0);
            $exp = (int)($cert['exp'] ?? 0);
            $now = time();
            if ($nbf <= 0 || $exp <= 0 || $now < $nbf || $now > $exp) {
                return false;
            }
            $caveats = $cert['caveats'] ?? null;
            if (!is_array($caveats)) {
                return false;
            }
            if (!isset($caveats['file_id']) || !is_string($caveats['file_id']) || !hash_equals($fileId, (string)$caveats['file_id'])) {
                return false;
            }
            $allowedCaveats = ['file_id' => true, 'max_bytes' => true, 'weak_ip' => true, 'weak_ua' => true];
            foreach (array_keys($caveats) as $caveatKey) {
                if (!is_string($caveatKey) || !isset($allowedCaveats[$caveatKey])) {
                    return false;
                }
            }
            if (array_key_exists('max_bytes', $caveats)
                && (!is_int($caveats['max_bytes']) || $caveats['max_bytes'] < 0)) {
                return false;
            }
            foreach (['weak_ip', 'weak_ua'] as $weakKey) {
                if (array_key_exists($weakKey, $caveats)
                    && (!is_string($caveats[$weakKey]) || !preg_match('/^[0-9a-f]{8}$/', $caveats[$weakKey]))) {
                    return false;
                }
            }
            $algo = self::deriveAlgo($pkARaw, $fileId, $kidA);
            if (!is_string($cert['rule_bits'] ?? null) || !hash_equals($algo['rule_bits'], (string)$cert['rule_bits'])) {
                return false;
            }
            $sigB64 = $cert['sig_a'] ?? null;
            if (!is_string($sigB64) || $sigB64 === '') {
                return false;
            }
            $sig = self::b64urlDecode($sigB64);
            if ($sig === null || !hash_equals(self::b64urlEncode($sig), $sigB64)) {
                return false;
            }
            $unsigned = $cert;
            unset($unsigned['sig_a']);
            return self::verifyDetached(self::canonical($unsigned), $sig, $pkARaw);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 验现场一次性合成 proof（互谓交叉锁定）：用 A_attest.pk_c 验 sig，核对 n/S/cert_id 与时间窗。
     * @param array<string,mixed> $proof
     * @param array<string,mixed> $cert
     */
    public static function verifyProof(
        array $proof,
        array $cert,
        string $n,
        string $S,
        string $certId
    ): bool {
        try {
            if (!is_string($proof['n'] ?? null) || !hash_equals($n, (string)$proof['n'])) {
                return false;
            }
            if (!is_string($proof['S'] ?? null) || !hash_equals($S, (string)$proof['S'])) {
                return false;
            }
            if (!is_string($proof['cert_id'] ?? null) || !hash_equals($certId, (string)$proof['cert_id'])) {
                return false;
            }
            $ts = (int)($proof['ts'] ?? 0);
            if ($ts <= 0 || abs(time() - $ts) > self::PROOF_TS_WINDOW) {
                return false;
            }
            $feat = $proof['feat'] ?? null;
            if (!is_string($feat) || !preg_match('/^[0-9a-f]{64}$/', $feat)) {
                return false;
            }
            $pkCB64 = $cert['pk_c'] ?? null;
            if (!is_string($pkCB64)) {
                return false;
            }
            $pkCRaw = self::b64urlDecode($pkCB64);
            if ($pkCRaw === null || strlen($pkCRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                return false;
            }
            $sigB64 = $proof['sig'] ?? null;
            if (!is_string($sigB64) || $sigB64 === '') {
                return false;
            }
            $sig = self::b64urlDecode($sigB64);
            if ($sig === null || !hash_equals(self::b64urlEncode($sig), $sigB64)) {
                return false;
            }
            $unsigned = $proof;
            unset($unsigned['sig']);
            return self::verifyDetached(self::canonical($unsigned), $sig, $pkCRaw);
        } catch (\Throwable $e) {
            return false;
        }
    }
}

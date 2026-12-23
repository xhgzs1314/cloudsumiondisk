<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Config;

/**
 * 独立见证签名服务的窄接口客户端（K-04，MK-SPEC §5.5）
 *
 * 只传公共参数 (file_id, ch, n, S)，只收 B_token；主网盘应用进程不接触 sk_B，
 * 也不得在见证服务不可达时本地兜底签发。
 */
final class MultiKeyWitnessClient
{
    public static function endpoint(): string
    {
        foreach (['CSD_MK_WITNESS_URL', 'MULTIKEY_WITNESS_URL'] as $env) {
            $value = getenv($env);
            if ($value !== false && trim((string)$value) !== '') {
                return trim((string)$value);
            }
        }
        $configured = Config::get('multikey_witness_url', '');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }
        return 'http://127.0.0.1:8130/sign';
    }

    private static function token(): string
    {
        foreach (['CSD_MK_WITNESS_TOKEN', 'MULTIKEY_WITNESS_TOKEN'] as $env) {
            $value = getenv($env);
            if ($value !== false && trim((string)$value) !== '') {
                return trim((string)$value);
            }
        }
        $configured = Config::get('multikey_witness_token', '');
        return is_string($configured) ? trim($configured) : '';
    }

    /**
     * 向独立见证签名服务申请 B 半现场票据。
     * @return array<string,mixed> B_token
     * @throws MultiKeyUnavailableException 服务不可达、超时、响应非法
     */
    public static function issueBToken(string $fileId, string $ch, string $n, string $S): array
    {
        $url = self::endpoint();
        $payload = json_encode([
            'file_id' => $fileId,
            'ch' => $ch,
            'n' => $n,
            'S' => $S,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new MultiKeyUnavailableException('witness payload encode failed');
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        $token = self::token();
        if ($token !== '') {
            $headers[] = 'X-MK-Witness-Token: ' . $token;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new MultiKeyUnavailableException('witness curl init failed');
        }
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 4);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($raw) || $code !== 200) {
            \App\Support\Logger::error('multi-key witness unavailable', [
                'errno' => $errno,
                'status' => $code,
            ]);
            throw new MultiKeyUnavailableException('witness service unavailable');
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['success']) || !is_array($data['B_token'] ?? null)) {
            \App\Support\Logger::error('multi-key witness invalid response');
            throw new MultiKeyUnavailableException('witness returned invalid token');
        }
        $bToken = $data['B_token'];
        if (!is_string($bToken['sig_b'] ?? null) || $bToken['sig_b'] === '') {
            throw new MultiKeyUnavailableException('witness token missing signature');
        }
        return $bToken;
    }
}

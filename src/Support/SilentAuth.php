<?php
declare(strict_types=1);

namespace App\Support;

use App\Http\Request;

/**
 * 静默人机验证：服务端签发短时票据，前端只采集被动信号，用户全程无感知。
 * 不依赖任何第三方脚本或 CDN；票据绑定会话与 UA，无法跨会话重放。
 */
final class SilentAuth
{
    private const TTL = 1800;
    private const MIN_DWELL_MS = 500;

    /** 签发票据：在渲染登录页时一次性写入表单隐藏域。 */
    public static function issue(): string
    {
        Session::start();
        $payload = [
            'v' => 1,
            'ts' => time(),
            'n' => bin2hex(random_bytes(12)),
            's' => session_id(),
            'u' => hash('sha256', self::userAgent()),
        ];
        $body = rtrim(strtr(base64_encode((string)json_encode($payload, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        return $body . '.' . self::sign($body);
    }

    /**
     * 校验票据与被动信号。
     * 浏览器表单提交强制校验；不携带票据且无 Origin/Referer 的直连 API 请求维持原逻辑。
     */
    public static function verify(Request $request): bool
    {
        if (!self::required($request)) {
            return true;
        }
        $token = (string)$request->post('sa_token', '');
        $honeypot = (string)$request->post('sa_hp', '');
        $dwell = (string)$request->post('sa_dwell', '');
        $acted = (string)$request->post('sa_act', '');
        if ($honeypot !== '' || $acted !== '1' || !ctype_digit($dwell) || (int)$dwell < self::MIN_DWELL_MS) {
            return false;
        }
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || !hash_equals(self::sign($parts[0]), $parts[1])) {
            return false;
        }
        $raw = base64_decode(strtr($parts[0], '-_', '+/') . str_repeat('=', (4 - strlen($parts[0]) % 4) % 4), true);
        if ($raw === false) {
            return false;
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload) || ($payload['v'] ?? null) !== 1) {
            return false;
        }
        $ts = $payload['ts'] ?? 0;
        if (!is_int($ts) || $ts > time() + 60 || time() - $ts > self::TTL) {
            return false;
        }
        Session::start();
        if (!hash_equals((string)($payload['s'] ?? ''), session_id())) {
            return false;
        }
        return hash_equals((string)($payload['u'] ?? ''), hash('sha256', self::userAgent()));
    }

    /** 是否需要校验：浏览器提交（带票据或来源头）才校验，直连 token 鉴权不受影响。 */
    public static function required(Request $request): bool
    {
        return $request->post('sa_token') !== null
            || $request->header('origin') !== ''
            || $request->header('referer') !== '';
    }

    private static function sign(string $body): string
    {
        return hash_hmac('sha256', $body, hash('sha256', (string)Config::get('app_key', '') . '|silent-auth'));
    }

    private static function userAgent(): string
    {
        return (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    }
}

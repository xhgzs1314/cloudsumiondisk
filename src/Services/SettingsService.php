<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Logger;
use App\Support\Settings;
use App\Support\Validator;

/**
 * 后台配置读写（P2 A-06/A-09）：结构化落盘 private/settings.php，操作写审计。
 */
final class SettingsService
{
    public static function mail(): array
    {
        $mail = Settings::get('setting_mail_array', []);
        $imap = Settings::get('mail_imaps', []);
        return [
            'smtp_host' => (string)($mail['smtp_host'] ?? ''),
            'smtp_port' => (int)($mail['smtp_port'] ?? 465),
            'smtp_secure' => (string)($mail['smtp_secure'] ?? 'ssl'),
            'smtp_user' => (string)($mail['smtp_user'] ?? ''),
            'smtp_pass' => (string)($mail['smtp_pass'] ?? ''),
            'imap_host' => (string)($imap['imap_host'] ?? ''),
        ];
    }

    public static function saveMail(array $post): array
    {
        $secure = (string)($post['smtp_secure'] ?? 'ssl');
        if (!in_array($secure, ['ssl', 'tls', ''], true)) {
            $secure = 'ssl';
        }
        $mail = [
            'smtp_host' => self::str($post, 'smtp_host'),
            'smtp_port' => self::int($post, 'smtp_port', 465),
            'smtp_secure' => $secure,
            'smtp_user' => self::str($post, 'smtp_user'),
            'smtp_pass' => self::str($post, 'smtp_pass'),
        ];
        $imap = ['imap_host' => self::str($post, 'imap_host')];
        $ok = Settings::update('setting_mail_array', $mail) && Settings::update('mail_imaps', $imap);
        if ($ok) {
            AuditService::record('config_mail_save', 'config', 'mail', null, 'host=' . $mail['smtp_host']);
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    public static function redis(): array
    {
        $cfg = Settings::get('redis_pz', []);
        return [
            'host' => (string)($cfg['host'] ?? '127.0.0.1'),
            'port' => (int)($cfg['port'] ?? 6379),
            'password' => (string)($cfg['password'] ?? ''),
        ];
    }

    public static function saveRedis(array $post): array
    {
        $values = [
            'host' => self::str($post, 'title', '127.0.0.1'),
            'port' => self::int($post, 'admin', 6379),
            'password' => self::str($post, 'call'),
        ];
        $ok = Settings::update('redis_pz', $values);
        if ($ok) {
            AuditService::record('config_redis_save', 'config', 'redis', null, 'host=' . $values['host']);
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    public static function oss(): array
    {
        $cfg = Settings::get('rainyun_oss', []);
        return [
            'access_key_id' => (string)($cfg['access_key_id'] ?? ''),
            'access_key_secret' => (string)($cfg['access_key_secret'] ?? ''),
            'bucket' => (string)($cfg['bucket'] ?? ''),
            'endpoint' => (string)($cfg['endpoint'] ?? ''),
            'region' => (string)($cfg['region'] ?? 'rainyun'),
        ];
    }

    public static function saveOss(array $post): array
    {
        $endpoint = self::str($post, 'smtp_user', '');
        if ($endpoint !== '' && !filter_var($endpoint, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'message' => '端点地址不合法'];
        }
        $values = [
            'access_key_id' => self::str($post, 'smtp_host'),
            'access_key_secret' => self::str($post, 'smtp_port'),
            'bucket' => self::str($post, 'smtp_secure'),
            'endpoint' => $endpoint,
            'region' => self::str($post, 'region', 'rainyun'),
        ];
        $ok = Settings::update('rainyun_oss', $values);
        if ($ok) {
            AuditService::record('config_oss_save', 'config', 'oss', null, 'bucket=' . $values['bucket']);
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    public static function space(): array
    {
        $cfg = Settings::get('setting_regist', []);
        return ['capacity' => (string)($cfg['capacity'] ?? '0.1'), 'rate' => (string)($cfg['rate'] ?? '0.5')];
    }

    public static function saveSpace(array $post): array
    {
        $capacity = self::str($post, 'title', '0.1');
        $rate = self::str($post, 'admin', '0.5');
        if (!is_numeric($capacity) || !is_numeric($rate) || (float)$capacity < 0 || (float)$rate < 0) {
            return ['ok' => false, 'message' => '数值不合法'];
        }
        $ok = Settings::update('setting_regist', ['capacity' => $capacity, 'rate' => $rate]);
        if ($ok) {
            AuditService::record('config_space_save', 'config', 'space', null, 'capacity=' . $capacity . ' rate=' . $rate);
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    public static function personal(): array
    {
        $cfg = Settings::get('website_array', []);
        return [
            'admin' => (string)($cfg['admin'] ?? 'admin'),
            'quascode' => (string)($cfg['quascode'] ?? ''),
            'notlogined' => (int)($cfg['notlogined'] ?? 5),
            'notlogined2' => (int)($cfg['notlogined2'] ?? 5),
        ];
    }

    public static function savePersonal(array $post): array
    {
        $adminPath = self::str($post, 'title', 'admin');
        if (!Validator::adminPath($adminPath)) {
            $adminPath = 'admin';
        }
        $values = [
            'admin' => $adminPath,
            'quascode' => self::str($post, 'admin'),
            'notlogined' => max(0, self::int($post, 'visitor', 5)),
            'notlogined2' => max(0, self::int($post, 'visitor2', 5)),
        ];
        $ok = Settings::update('website_array', $values);
        if ($ok) {
            AuditService::record('config_site_save', 'config', 'site', null, 'admin=' . $adminPath);
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    /** 单文件上传上限（MB）：后台可配，默认 100，硬边界 1~10240。 */
    public const MAX_UPLOAD_MB_DEFAULT = 100;
    public const MAX_UPLOAD_MB_MIN = 1;
    public const MAX_UPLOAD_MB_MAX = 10240;

    /** @return array{max_mb:int} */
    public static function upload(): array
    {
        $raw = Settings::value('upload_limit', 'max_mb', self::MAX_UPLOAD_MB_DEFAULT);
        $mb = is_numeric($raw) ? (int)$raw : self::MAX_UPLOAD_MB_DEFAULT;
        return ['max_mb' => self::clampUploadMb($mb)];
    }

    /** @return array{ok:bool,message:string} */
    public static function saveUpload(array $post): array
    {
        $mb = self::int($post, 'max_mb', self::MAX_UPLOAD_MB_DEFAULT);
        if ($mb < self::MAX_UPLOAD_MB_MIN || $mb > self::MAX_UPLOAD_MB_MAX) {
            return ['ok' => false, 'message' => '单文件上限须在 1 ~ 10240 MB 之间'];
        }
        $ok = Settings::update('upload_limit', ['max_mb' => $mb]);
        if ($ok) {
            AuditService::record('config_upload_save', 'config', 'upload', null, 'max_mb=' . $mb);
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    public static function clampUploadMb(int $mb): int
    {
        return max(self::MAX_UPLOAD_MB_MIN, min(self::MAX_UPLOAD_MB_MAX, $mb));
    }

    /** 优先存储位置：oss（默认）| local；对象存储不可用时自动回退本地。 */
    public const STORAGE_PRIORITY_DEFAULT = 'oss';

    /** @return array{priority:string} */
    public static function storage(): array
    {
        $raw = Settings::get('storage_priority', []);
        $priority = is_array($raw) ? strtolower(trim((string)($raw['priority'] ?? self::STORAGE_PRIORITY_DEFAULT))) : self::STORAGE_PRIORITY_DEFAULT;
        if (!in_array($priority, ['oss', 'local'], true)) {
            $priority = self::STORAGE_PRIORITY_DEFAULT;
        }
        return ['priority' => $priority];
    }

    /** @param array<string,mixed> $post @return array{ok:bool,message:string} */
    public static function saveStorage(array $post): array
    {
        $priority = strtolower(trim((string)($post['priority'] ?? '')));
        if (!in_array($priority, ['oss', 'local'], true)) {
            return ['ok' => false, 'message' => '优先存储位置须为 OSS 或本地存储'];
        }
        $ok = Settings::update('storage_priority', ['priority' => $priority]);
        if ($ok) {
            AuditService::record('config_storage_save', 'config', 'storage', null, 'priority=' . $priority);
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    public static function download(): array
    {
        $cfg = Settings::get('speed_download_arr', []);
        return [
            'a' => (int)($cfg['a'] ?? 102400), 'b' => (int)($cfg['b'] ?? 256000),
            'c' => (int)($cfg['c'] ?? 512000), 'd' => (int)($cfg['d'] ?? 768000),
            'e' => (int)($cfg['e'] ?? 1224000), 'f' => (int)($cfg['f'] ?? 1536000),
            'g' => (int)($cfg['g'] ?? 1836000),
        ];
    }

    public static function saveDownload(array $post): array
    {
        $values = [];
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $key) {
            $values[$key] = max(0, self::int($post, $key, 0));
        }
        $ok = Settings::update('speed_download_arr', $values);
        if ($ok) {
            AuditService::record('config_download_save', 'config', 'download', null, json_encode($values));
        }
        return ['ok' => $ok, 'message' => $ok ? '修改成功' : '修改失败，请检查文件权限'];
    }

    private static function str(array $post, string $key, string $default = ''): string
    {
        return isset($post[$key]) && is_string($post[$key]) ? trim($post[$key]) : $default;
    }

    private static function int(array $post, string $key, int $default = 0): int
    {
        return isset($post[$key]) && is_numeric($post[$key]) ? (int)$post[$key] : $default;
    }
}

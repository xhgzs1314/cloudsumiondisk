<?php
declare(strict_types=1);

namespace App\Storage;

use App\Support\Settings;
use RuntimeException;

/**
 * 存储适配器选择（P2 A-07）
 * 文件记录 asets 约定：
 *  - 本地：`<uid>/<fileid>_<name>`（相对 storage/uploads）
 *  - S3  ：`s3::><fileid>_<name>`（相对 bucket）
 */
final class StorageManager
{
    private static ?LocalStorage $local = null;

    public static function local(): LocalStorage
    {
        if (self::$local === null) {
            self::$local = new LocalStorage(CSD_STORAGE_PATH . '/uploads');
        }
        return self::$local;
    }

    /** @return array<string,mixed> */
    public static function s3Config(): array
    {
        $config = Settings::get('rainyun_oss', []);
        if (!is_array($config)) {
            $config = [];
        }
        // 12-factor 环境变量覆盖（便于容器/联调/多环境切换，避免把密钥写进仓库配置）
        $envMap = [
            'endpoint' => 'CSD_S3_ENDPOINT',
            'bucket' => 'CSD_S3_BUCKET',
            'access_key_id' => 'CSD_S3_ACCESS_KEY',
            'access_key_secret' => 'CSD_S3_SECRET_KEY',
            'region' => 'CSD_S3_REGION',
            'cacert' => 'CSD_S3_CA_BUNDLE',
            'strategy' => 'CSD_S3_STRATEGY',
        ];
        foreach ($envMap as $key => $envName) {
            $value = getenv($envName);
            if ($value !== false && $value !== '') {
                $config[$key] = $value;
            }
        }
        if (getenv('CSD_S3_FORCE') === '1') {
            $config['strategy'] = 's3';
        }
        if (empty($config['region'])) {
            $config['region'] = 'rainyun';
        }
        return $config;
    }

    public static function s3Ready(): bool
    {
        $config = self::s3Config();
        return !empty($config['bucket'])
            && !empty($config['access_key_id'])
            && !empty($config['access_key_secret']);
    }

    public static function s3(): S3Storage
    {
        return new S3Storage(self::s3Config());
    }

    /**
     * 上传前选择目标适配器：
     * - 后台「优先存储位置」决定默认落点（默认 OSS 优先；可选本地优先）；
     * - 优先目标不可用（OSS 未配置/本地空间不足）时回退另一侧；
     * - 配置 strategy=s3（或 CSD_S3_FORCE=1）仍强制全部对象走 S3；
     * - 环境变量 CSD_STORAGE_PRIORITY=oss|local 可覆盖后台配置。
     * @return array{name:string,storage:StorageInterface}
     */
    public static function forUpload(int $bytes): array
    {
        $free = @disk_free_space(CSD_STORAGE_PATH) ?: @disk_free_space(CSD_ROOT);
        $margin = 256 * 1024 * 1024;
        $localOk = $free === false || (int)$free > ($bytes + $margin);
        $s3Config = self::s3Config();
        $s3Ready = self::s3Ready();
        $forceS3 = $s3Ready && strtolower((string)($s3Config['strategy'] ?? '')) === 's3';
        if ($forceS3) {
            return ['name' => 's3', 'storage' => self::s3()];
        }
        $priority = 'oss';
        try {
            $priority = \App\Services\SettingsService::storage()['priority'];
        } catch (\Throwable $e) {
            $priority = 'oss';
        }
        $envPriority = strtolower(trim((string)getenv('CSD_STORAGE_PRIORITY')));
        if (in_array($envPriority, ['oss', 'local'], true)) {
            $priority = $envPriority;
        }
        if ($priority === 'oss') {
            if ($s3Ready) {
                return ['name' => 's3', 'storage' => self::s3()];
            }
            return ['name' => 'local', 'storage' => self::local()];
        }
        // 本地优先：本地空间不足且对象存储可用时回退 OSS。
        if ($localOk || !$s3Ready) {
            return ['name' => 'local', 'storage' => self::local()];
        }
        return ['name' => 's3', 'storage' => self::s3()];
    }

    /**
     * @return array{driver:string,storage:StorageInterface,key:string}
     */
    public static function forRecord(string $asets): array
    {
        if (str_starts_with($asets, 's3::>')) {
            return ['driver' => 's3', 'storage' => self::s3(), 'key' => substr($asets, 5)];
        }
        return ['driver' => 'local', 'storage' => self::local(), 'key' => ltrim($asets, '/')];
    }

    public static function deleteRecord(string $asets): void
    {
        if ($asets === '' || $asets === 'null') {
            return;
        }
        $target = self::forRecord($asets);
        try {
            $target['storage']->delete($target['key']);
        } catch (RuntimeException $e) {
            \App\Support\Logger::warning('storage delete failed: ' . $e->getMessage(), ['asets' => $asets]);
        }
    }

    public static function sizeOfRecord(string $asets): ?int
    {
        try {
            $target = self::forRecord($asets);
            return $target['storage']->size($target['key']);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 读取对象指定区间字节（预览/文本读取；仅用于受控长度，避免整文件入内存）。
     */
    public static function readBytes(string $asets, int $offset = 0, int $length = 262144): ?string
    {
        $offset = max(0, $offset);
        $length = max(0, $length);
        if ($length === 0) {
            return '';
        }
        try {
            if (str_starts_with($asets, 's3::>')) {
                $target = self::forRecord($asets);
                $url = $target['storage']->presignedUrl($target['key'], 300);
                if ($url === '') {
                    return null;
                }
                $ch = curl_init($url);
                S3Storage::applyCurlTls($ch, self::s3Config());
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
                curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Range: bytes=' . $offset . '-' . ($offset + $length - 1)]);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                $data = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
                if (!is_string($data) || ($code >= 400)) {
                    return null;
                }
                return $data;
            }
            $local = self::local();
            $path = $local->pathFor(ltrim($asets, '/'));
            if (!is_file($path)) {
                return null;
            }
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                return null;
            }
            if ($offset > 0) {
                fseek($handle, $offset);
            }
            $data = fread($handle, $length);
            fclose($handle);
            return is_string($data) ? $data : null;
        } catch (\Throwable $e) {
            \App\Support\Logger::warning('read bytes failed: ' . $e->getMessage());
            return null;
        }
    }

    public static function reset(): void
    {
        self::$local = null;
    }
}

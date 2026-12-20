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

    public static function s3(): S3Storage
    {
        $config = Settings::get('rainyun_oss', []);
        if (!is_array($config)) {
            $config = [];
        }
        if (empty($config['region'])) {
            $config['region'] = 'rainyun';
        }
        return new S3Storage($config);
    }

    /**
     * 上传前选择目标适配器：本地空间充足走本地，否则走 S3。
     * @return array{name:string,storage:StorageInterface}
     */
    public static function forUpload(int $bytes): array
    {
        $free = @disk_free_space(CSD_STORAGE_PATH) ?: @disk_free_space(CSD_ROOT);
        $margin = 256 * 1024 * 1024;
        $localOk = $free === false || (int)$free > ($bytes + $margin);
        $s3Config = Settings::get('rainyun_oss', []);
        $s3Ready = is_array($s3Config)
            && !empty($s3Config['bucket'])
            && !empty($s3Config['access_key_id'])
            && !empty($s3Config['access_key_secret']);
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

    public static function reset(): void
    {
        self::$local = null;
    }
}

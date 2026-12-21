<?php
declare(strict_types=1);

namespace App\Services;

use App\Jobs\BuildZipJob;
use App\Jobs\Queue;
use App\Repositories\FileRepository;
use App\Storage\StorageManager;
use App\Support\Logger;
use App\Support\RedisClient;
use App\Support\Security;
use App\Support\Validator;

/**
 * 批量下载打包服务（P3 F-09）
 * 打包动作由队列任务 BuildZipJob 在 worker 中执行；状态保存在 Redis（TTL 24h）。
 */
final class ExportService
{
    private const TTL = 86400;
    private const PREFIX = 'csd:export:';

    /**
     * @param array<int,string> $encFileIds
     * @param array<int,string> $dirIds
     * @param Queue|null $queue 可注入自定义前缀队列（测试隔离）
     * @return array{success:bool,message:string,id?:string,status?:string}
     */
    public static function requestZip(string $uid, array $encFileIds, array $dirIds, ?Queue $queue = null): array
    {
        if (!class_exists('ZipArchive')) {
            return ['success' => false, 'message' => '服务器未启用 ZIP 扩展，无法打包下载'];
        }
        $collected = FileService::collectFilesForExport($uid, $encFileIds, $dirIds);
        if (empty($collected['files'])) {
            return ['success' => false, 'message' => '没有可打包的有效文件'];
        }
        $fileIds = array_map(static fn (array $r): string => (string)$r['id'], $collected['files']);
        $id = bin2hex(random_bytes(12));
        $record = [
            'id' => $id,
            'uid' => $uid,
            'file_ids' => $fileIds,
            'status' => 'pending',
            'created_at' => time(),
            'updated_at' => time(),
            'file_count' => 0,
            'size' => 0,
            'error' => '',
        ];
        try {
            RedisClient::connection()->setex(self::key($id), self::TTL, (string)json_encode($record));
            $jobId = ($queue ?? new Queue())->push(BuildZipJob::class, ['export_id' => $id, 'uid' => $uid], 0, 3);
        } catch (\Throwable $e) {
            Logger::error('export enqueue failed: ' . $e->getMessage());
            return ['success' => false, 'message' => '打包任务创建失败，请稍后重试'];
        }
        AuditService::record('export_request', 'export', $id, $uid, 'files=' . count($fileIds) . ' job=' . $jobId);
        return ['success' => true, 'message' => '打包任务已创建', 'id' => $id, 'status' => 'pending'];
    }

    /** @return array{ok:bool,status:string,message:string,file_count?:int,size?:int,download?:string} */
    public static function status(string $uid, string $id): array
    {
        $record = self::record($id);
        if ($record === null) {
            return ['ok' => false, 'status' => 'expired', 'message' => '打包任务不存在或已过期'];
        }
        if ((string)($record['uid'] ?? '') !== $uid) {
            return ['ok' => false, 'status' => 'forbidden', 'message' => '无权查看该打包任务'];
        }
        $status = (string)($record['status'] ?? 'pending');
        $out = [
            'ok' => true,
            'status' => $status,
            'message' => match ($status) {
                'ready' => '打包完成，可开始下载',
                'failed' => '打包失败：' . (string)($record['error'] ?? '未知错误'),
                'processing' => '正在打包，请稍候',
                default => '已进入打包队列',
            },
            'file_count' => (int)($record['file_count'] ?? 0),
            'size' => (int)($record['size'] ?? 0),
        ];
        if ($status === 'ready') {
            $out['download'] = '/files/export.php?id=' . rawurlencode($id);
        }
        return $out;
    }

    /** @return array{files:int,size:int,path:string} */
    public static function build(string $id): array
    {
        $record = self::record($id);
        if ($record === null) {
            throw new \RuntimeException('export record not found');
        }
        $uid = (string)$record['uid'];
        $fileIds = is_array($record['file_ids'] ?? null) ? $record['file_ids'] : [];
        if (empty($fileIds)) {
            throw new \RuntimeException('export has no files');
        }
        self::save($id, ['status' => 'processing', 'updated_at' => time(), 'error' => '']);
        $fileRepo = new FileRepository();
        $dir = self::exportDir();
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('unable to create export directory');
        }
        $zipPath = $dir . '/' . $id . '.zip';
        $tmpPath = $zipPath . '.tmp';
        @unlink($tmpPath);
        $zip = new \ZipArchive();
        if ($zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('unable to open zip archive');
        }
        $usedNames = [];
        $added = 0;
        $tempFiles = [];
        try {
            foreach ($fileIds as $fileId) {
                $row = $fileRepo->findOwned($uid, (string)$fileId);
                if ($row === null) {
                    continue;
                }
                $entry = Security::safeFilename((string)$row['names']);
                if ($entry === '' || $entry === 'download') {
                    continue;
                }
                $baseName = pathinfo($entry, PATHINFO_FILENAME);
                $ext = pathinfo($entry, PATHINFO_EXTENSION);
                $candidate = $entry;
                $i = 2;
                while (isset($usedNames[mb_strtolower($candidate)])) {
                    $candidate = $baseName . '_' . $i++ . ($ext !== '' ? '.' . $ext : '');
                }
                $usedNames[mb_strtolower($candidate)] = true;

                $sourcePath = self::localSourcePath((string)$row['asets'], $tempFiles);
                if ($sourcePath === null || !is_file($sourcePath)) {
                    continue;
                }
                $zip->addFile($sourcePath, $candidate);
                $added++;
            }
            if ($added === 0) {
                throw new \RuntimeException('no accessible files to export');
            }
            if (!$zip->close()) {
                throw new \RuntimeException('unable to close zip archive');
            }
            $zip = null;
            if (!@rename($tmpPath, $zipPath)) {
                throw new \RuntimeException('unable to finalize zip archive');
            }
            $size = (int)(@filesize($zipPath) ?: 0);
            self::save($id, [
                'status' => 'ready',
                'updated_at' => time(),
                'file_count' => $added,
                'size' => $size,
                'error' => '',
            ]);
            AuditService::record('export_ready', 'export', $id, $uid, 'files=' . $added . ' size=' . $size);
            return ['files' => $added, 'size' => $size, 'path' => $zipPath];
        } catch (\Throwable $e) {
            if ($zip instanceof \ZipArchive) {
                @$zip->close();
            }
            @unlink($tmpPath);
            self::save($id, ['status' => 'failed', 'updated_at' => time(), 'error' => $e->getMessage()]);
            throw $e;
        } finally {
            foreach ($tempFiles as $tmp) {
                @unlink($tmp);
            }
        }
    }

    /** @return array{ok:bool,status:int,error:string,path?:string,name?:string,size?:int} */
    public static function download(string $uid, string $id): array
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $id)) {
            return ['ok' => false, 'status' => 400, 'error' => '无效的打包编号'];
        }
        $record = self::record($id);
        if ($record === null) {
            return ['ok' => false, 'status' => 404, 'error' => '打包文件不存在或已过期，请重新打包'];
        }
        if ((string)$record['uid'] !== $uid) {
            return ['ok' => false, 'status' => 403, 'error' => '无权下载该打包文件'];
        }
        if ((string)$record['status'] !== 'ready') {
            return ['ok' => false, 'status' => 409, 'error' => '打包尚未完成'];
        }
        $path = self::exportDir() . '/' . $id . '.zip';
        if (!is_file($path)) {
            return ['ok' => false, 'status' => 404, 'error' => '打包文件已清理，请重新打包'];
        }
        AuditService::record('export_download', 'export', $id, $uid, 'size=' . (int)@filesize($path));
        return [
            'ok' => true,
            'status' => 200,
            'error' => '',
            'path' => $path,
            'name' => 'CloudsumionFiles_' . date('Ymd_His') . '.zip',
            'size' => (int)@filesize($path),
        ];
    }

    /** 清理过期打包文件（Redis 键自然过期，磁盘文件由任务或下载时清理）。 */
    public static function cleanupExpired(int $ttl = self::TTL): int
    {
        $dir = self::exportDir();
        if (!is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        $cutoff = time() - $ttl;
        foreach (glob($dir . '/*.zip') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < $cutoff && @unlink($file)) {
                $removed++;
            }
        }
        foreach (glob($dir . '/*.tmp') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < $cutoff && @unlink($file)) {
                $removed++;
            }
        }
        return $removed;
    }

    private static function exportDir(): string
    {
        return CSD_STORAGE_PATH . '/exports';
    }

    private static function key(string $id): string
    {
        return self::PREFIX . $id;
    }

    /** @return array<string,mixed>|null */
    private static function record(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $id)) {
            return null;
        }
        try {
            $raw = RedisClient::connection()->get(self::key($id));
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $patch */
    private static function save(string $id, array $patch): void
    {
        $record = self::record($id);
        if ($record === null) {
            return;
        }
        $record = array_merge($record, $patch);
        try {
            $ttl = max(60, (int)($record['created_at'] ?? time()) + self::TTL - time());
            RedisClient::connection()->setex(self::key($id), $ttl, (string)json_encode($record));
        } catch (\Throwable $e) {
            Logger::error('export save failed: ' . $e->getMessage());
        }
    }

    /** @param array<int,string> $tempFiles */
    private static function localSourcePath(string $asets, array &$tempFiles): ?string
    {
        try {
            $target = StorageManager::forRecord($asets);
        } catch (\Throwable $e) {
            return null;
        }
        if ($target['storage'] instanceof \App\Storage\LocalStorage) {
            $path = $target['storage']->pathFor($target['key']);
            return is_file($path) ? $path : null;
        }
        $url = $target['storage']->presignedUrl($target['key'], 300);
        if ($url === '') {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'csd_export_');
        if ($tmp === false) {
            return null;
        }
        $fp = @fopen($tmp, 'wb');
        if ($fp === false) {
            @unlink($tmp);
            return null;
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fp);
        if ($ok === false || $code >= 400) {
            @unlink($tmp);
            return null;
        }
        $tempFiles[] = $tmp;
        return $tmp;
    }
}

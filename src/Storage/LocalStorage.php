<?php
declare(strict_types=1);

namespace App\Storage;

use RuntimeException;

/**
 * 本地存储适配器（P2 A-07）
 * 根目录默认 storage/uploads（Web 根 public/ 之外，禁止直接访问）。
 */
final class LocalStorage implements StorageInterface
{
    private string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        $this->baseDir = rtrim($baseDir ?? (CSD_STORAGE_PATH . '/uploads'), '/\\');
        if (!is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0755, true);
        }
    }

    public function driver(): string
    {
        return 'local';
    }

    public function baseDir(): string
    {
        return $this->baseDir;
    }

    public function pathFor(string $key): string
    {
        $this->assertSafeKey($key);
        return $this->baseDir . '/' . $key;
    }

    public function putRange(string $key, int $start, string $data): int
    {
        if ($start < 0) {
            throw new RuntimeException('invalid start offset');
        }
        $path = $this->pathFor($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('unable to create storage directory');
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('unable to open upload target');
        }
        if (fseek($handle, $start) !== 0) {
            fclose($handle);
            throw new RuntimeException('unable to seek upload target');
        }
        $written = fwrite($handle, $data);
        fclose($handle);
        if ($written === false) {
            throw new RuntimeException('unable to write upload data');
        }
        return $written;
    }

    public function move(string $fromKey, string $toKey): void
    {
        $from = $this->pathFor($fromKey);
        $to = $this->pathFor($toKey);
        if (!is_file($from)) {
            throw new RuntimeException('source file not found');
        }
        $dir = dirname($to);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('unable to create target directory');
        }
        if (!@rename($from, $to)) {
            if (!@copy($from, $to)) {
                throw new RuntimeException('unable to finalize file');
            }
            @unlink($from);
        }
    }

    public function delete(string $key): void
    {
        $path = $this->pathFor($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function exists(string $key): bool
    {
        return is_file($this->pathFor($key));
    }

    public function size(string $key): ?int
    {
        $path = $this->pathFor($key);
        if (!is_file($path)) {
            return null;
        }
        $size = @filesize($path);
        return $size === false ? null : (int)$size;
    }

    public function streamToOutput(string $key, int $chunkSize, ?callable $throttle = null): void
    {
        $path = $this->pathFor($key);
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot open file for reading');
        }
        $chunkSize = max(1, $chunkSize);
        $sent = 0;
        while (!feof($handle)) {
            $buffer = fread($handle, $chunkSize);
            if ($buffer === false) {
                break;
            }
            if ($buffer === '') {
                continue;
            }
            echo $buffer;
            if (PHP_SAPI !== 'cli') {
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            }
            $sent += strlen($buffer);
            if ($throttle !== null) {
                $throttle(strlen($buffer), $sent);
            }
        }
        fclose($handle);
    }

    public function beginMultipart(string $key): string
    {
        throw new RuntimeException('local storage does not use multipart upload');
    }

    public function uploadPart(string $key, string $uploadId, int $partNumber, string $data): array
    {
        throw new RuntimeException('local storage does not use multipart upload');
    }

    public function completeMultipart(string $key, string $uploadId, array $parts): void
    {
        throw new RuntimeException('local storage does not use multipart upload');
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        // nothing to do for local storage
    }

    public function presignedUrl(string $key, int $ttl = 3600): string
    {
        return '';
    }

    public function presignedRangeUrl(string $key, int $start, int $end, int $ttl = 300): string
    {
        return '';
    }

    public function presignedUploadPartUrl(string $key, string $uploadId, int $partNumber, int $ttl = 3600): string
    {
        return '';
    }

    public function listParts(string $key, string $uploadId): array
    {
        return [];
    }

    private function assertSafeKey(string $key): void
    {
        if ($key === '' || str_contains($key, "\0") || str_contains($key, '\\')
            || str_starts_with($key, '/') || str_contains($key, '..') || str_contains($key, ':')) {
            throw new RuntimeException('invalid storage key');
        }
        $parts = explode('/', $key);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new RuntimeException('invalid storage key');
            }
        }
    }
}

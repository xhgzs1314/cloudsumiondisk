<?php
declare(strict_types=1);

namespace App\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use RuntimeException;
use Throwable;

/**
 * S3 兼容对象存储适配器（P2 A-07）
 * endpoint / bucket / 密钥全部来自配置；默认开启 TLS 校验。
 * asets 前缀 `s3::>` 由 StorageManager 负责解析，本适配器只接受对象 Key。
 */
final class S3Storage implements StorageInterface
{
    /** @var array<string,mixed> */
    private array $config;
    private ?S3Client $client = null;

    /** @param array<string,mixed> $config */
    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public function driver(): string
    {
        return 's3';
    }

    private function client(): S3Client
    {
        if ($this->client === null) {
            $endpoint = (string)($this->config['endpoint'] ?? '');
            $key = (string)($this->config['access_key_id'] ?? '');
            $secret = (string)($this->config['access_key_secret'] ?? '');
            $bucket = (string)($this->config['bucket'] ?? '');
            if ($endpoint === '' || $key === '' || $secret === '' || $bucket === '') {
                throw new RuntimeException('s3 storage is not configured');
            }
            $this->client = new S3Client([
                'version' => 'latest',
                'region' => (string)($this->config['region'] ?? 'rainyun'),
                'endpoint' => rtrim($endpoint, '/'),
                'credentials' => ['key' => $key, 'secret' => $secret],
                'http' => ['verify' => true],
                'use_path_style_endpoint' => true,
                'suppress_php_deprecation_warning' => true,
            ]);
        }
        return $this->client;
    }

    private function bucket(): string
    {
        $bucket = (string)($this->config['bucket'] ?? '');
        if ($bucket === '') {
            throw new RuntimeException('s3 bucket is not configured');
        }
        return $bucket;
    }

    public function putRange(string $key, int $start, string $data): int
    {
        throw new RuntimeException('s3 storage uses multipart upload');
    }

    public function move(string $fromKey, string $toKey): void
    {
        $this->client()->copy($this->bucket(), $fromKey, $toKey);
        $this->delete($fromKey);
    }

    public function delete(string $key): void
    {
        $this->client()->deleteObject(['Bucket' => $this->bucket(), 'Key' => $key]);
    }

    public function exists(string $key): bool
    {
        return $this->size($key) !== null;
    }

    public function size(string $key): ?int
    {
        try {
            $result = $this->client()->headObject(['Bucket' => $this->bucket(), 'Key' => $key]);
            $length = $result['ContentLength'] ?? null;
            return $length === null ? null : (int)$length;
        } catch (AwsException $e) {
            if ((int)$e->getStatusCode() === 404) {
                return null;
            }
            throw new RuntimeException('s3 head failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function streamToOutput(string $key, int $chunkSize, ?callable $throttle = null): void
    {
        $url = $this->presignedUrl($key, 3600);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 0);
        $sent = 0;
        $chunkSize = max(1, $chunkSize);
        curl_setopt($ch, CURLOPT_BUFFERSIZE, $chunkSize);
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $data) use (&$sent, $throttle) {
            if ($data === '') {
                return 0;
            }
            echo $data;
            if (PHP_SAPI !== 'cli') {
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            }
            $len = strlen($data);
            $sent += $len;
            if ($throttle !== null) {
                $throttle($len, $sent);
            }
            return $len;
        });
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($ok === false || $code >= 400) {
            throw new RuntimeException('s3 stream failed: ' . ($err !== '' ? $err : ('HTTP ' . $code)));
        }
    }

    public function beginMultipart(string $key): string
    {
        $result = $this->client()->createMultipartUpload([
            'Bucket' => $this->bucket(),
            'Key' => $key,
        ]);
        $uploadId = (string)($result['UploadId'] ?? '');
        if ($uploadId === '') {
            throw new RuntimeException('unable to init multipart upload');
        }
        return $uploadId;
    }

    public function uploadPart(string $key, string $uploadId, int $partNumber, string $data): array
    {
        $result = $this->client()->uploadPart([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
            'Body' => $data,
        ]);
        $etag = (string)($result['ETag'] ?? '');
        if ($etag === '') {
            throw new RuntimeException('s3 upload part failed');
        }
        return ['PartNumber' => $partNumber, 'ETag' => $etag];
    }

    public function completeMultipart(string $key, string $uploadId, array $parts): void
    {
        usort($parts, static fn ($a, $b) => $a['PartNumber'] <=> $b['PartNumber']);
        $this->client()->completeMultipartUpload([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => array_values($parts)],
        ]);
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        try {
            $this->client()->abortMultipartUpload([
                'Bucket' => $this->bucket(),
                'Key' => $key,
                'UploadId' => $uploadId,
            ]);
        } catch (Throwable $e) {
            // best effort
        }
    }

    public function presignedUrl(string $key, int $ttl = 3600): string
    {
        $command = $this->client()->getCommand('GetObject', [
            'Bucket' => $this->bucket(),
            'Key' => $key,
        ]);
        return (string)$this->client()
            ->createPresignedRequest($command, '+' . max(60, $ttl) . ' seconds')
            ->getUri();
    }
}

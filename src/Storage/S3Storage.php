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

    /**
     * 解析 CA 证书包：支持配置 cacert、环境变量 CSD_CA_BUNDLE、私有目录 private/certs/cacert.pem。
     * 找不到时返回 null，由系统/OpenSSL 默认证书库决定（始终保持 TLS 校验开启）。
     * @param array<string,mixed> $config
     */
    public static function resolveCaBundle(array $config): ?string
    {
        $candidates = [];
        $configured = trim((string)($config['cacert'] ?? ''));
        if ($configured !== '') {
            $candidates[] = $configured;
        }
        $env = getenv('CSD_CA_BUNDLE');
        if ($env !== false && trim((string)$env) !== '') {
            $candidates[] = (string)$env;
        }
        if (defined('CSD_PRIVATE_PATH')) {
            $candidates[] = CSD_PRIVATE_PATH . '/certs/cacert.pem';
        }
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * 对原生 curl 句柄统一应用 TLS 校验与 CA 包（不关闭校验）。
     * @param array<string,mixed> $config
     */
    public static function applyCurlTls(\CurlHandle $ch, array $config): void
    {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $ca = self::resolveCaBundle($config);
        if ($ca !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
        }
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
            $ca = self::resolveCaBundle($this->config);
            $this->client = new S3Client([
                'version' => 'latest',
                'region' => (string)($this->config['region'] ?? 'rainyun'),
                'endpoint' => rtrim($endpoint, '/'),
                'credentials' => ['key' => $key, 'secret' => $secret],
                'http' => [
                    'verify' => $ca ?? true,
                    'connect_timeout' => 10,
                ],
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
        self::applyCurlTls($ch, $this->config);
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

    /**
     * 范围绑定预签名下载 URL：Range 头纳入 SigV4 签名，客户端只能请求指定字节区间。
     */
    public function presignedRangeUrl(string $key, int $start, int $end, int $ttl = 300): string
    {
        $start = max(0, $start);
        $end = max($start, $end);
        $endpoint = rtrim((string)($this->config['endpoint'] ?? ''), '/');
        $accessKey = (string)($this->config['access_key_id'] ?? '');
        $secret = (string)($this->config['access_key_secret'] ?? '');
        $bucket = $this->bucket();
        if ($endpoint === '' || $accessKey === '' || $secret === '') {
            throw new RuntimeException('s3 storage is not configured');
        }
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
        $uri = $endpoint . '/' . rawurlencode($bucket) . '/' . $encodedKey;
        $range = 'bytes=' . $start . '-' . $end;
        $request = new \GuzzleHttp\Psr7\Request('GET', $uri, ['Range' => $range]);
        $signer = new RangeSignatureV4('s3', (string)($this->config['region'] ?? 'rainyun'));
        $credentials = new \Aws\Credentials\Credentials($accessKey, $secret);
        $ttl = max(60, min(604800, $ttl));
        $signed = $signer->presign($request, $credentials, '+' . $ttl . ' seconds');
        return (string)$signed->getUri();
    }

    public function presignedUploadPartUrl(string $key, string $uploadId, int $partNumber, int $ttl = 3600): string
    {
        $command = $this->client()->getCommand('UploadPart', [
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
        ]);
        return (string)$this->client()
            ->createPresignedRequest($command, '+' . max(60, min(604800, $ttl)) . ' seconds')
            ->getUri();
    }

    /**
     * 列出当前 multipart upload 在 S3 端实际已接收的分片（服务端权威，用于直传完成校验）。
     * @return array<int,array{PartNumber:int,ETag:string,Size:int}>
     */
    public function listParts(string $key, string $uploadId): array
    {
        $parts = [];
        $marker = null;
        do {
            $args = [
                'Bucket' => $this->bucket(),
                'Key' => $key,
                'UploadId' => $uploadId,
            ];
            if ($marker !== null) {
                $args['PartNumberMarker'] = $marker;
            }
            $result = $this->client()->listParts($args);
            foreach (($result['Parts'] ?? []) as $part) {
                $number = (int)($part['PartNumber'] ?? 0);
                if ($number <= 0) {
                    continue;
                }
                $parts[$number] = [
                    'PartNumber' => $number,
                    'ETag' => (string)($part['ETag'] ?? ''),
                    'Size' => (int)($part['Size'] ?? 0),
                ];
            }
            $truncated = !empty($result['IsTruncated']);
            $next = (int)($result['NextPartNumberMarker'] ?? 0);
            $marker = ($truncated && $next > 0) ? $next : null;
        } while ($marker !== null);
        ksort($parts);
        return array_values($parts);
    }
}

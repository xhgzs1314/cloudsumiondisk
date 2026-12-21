<?php
/**
 * RainYun S3 真实链路测试 / 压测工具（第五轮）
 *
 * 用法：php tests/tools/s3-bench.php <command> [options]
 * 配置来源：环境变量 S3_ENDPOINT/S3_BUCKET/S3_AK/S3_SK/S3_REGION/S3_CACERT，
 *           或本地 private/s3.local.php（不入库）。
 *
 * 注意：所有测试对象放在 _bench/ 前缀下，测试结束请执行 cleanup。
 * 严禁把凭据写入源码 / 文档 / 测试输出。
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use Aws\CommandPool;
use Aws\S3\S3Client;

final class S3Bench
{
    /** @var array<string,mixed> */
    private array $cfg;
    private string $root;
    private string $workDir;

    public function __construct()
    {
        $this->root = dirname(__DIR__, 2);
        $local = [];
        $file = $this->root . '/private/s3.local.php';
        if (is_file($file)) {
            $loaded = include $file;
            if (is_array($loaded)) {
                $local = $loaded;
            }
        }
        $env = static fn (string $k): string => (string)(getenv($k) ?: '');
        $this->cfg = [
            'endpoint' => $env('S3_ENDPOINT') ?: ($env('S3_EP') ?: (string)($local['endpoint'] ?? 'https://cn-nb2.rains3.com')),
            'region' => $env('S3_REGION') ?: (string)($local['region'] ?? 'rainyun'),
            'bucket' => $env('S3_BUCKET') ?: (string)($local['bucket'] ?? ''),
            'access_key_id' => $env('S3_AK') ?: (string)($local['access_key_id'] ?? ''),
            'access_key_secret' => $env('S3_SK') ?: (string)($local['access_key_secret'] ?? ''),
            'cacert' => $env('S3_CACERT') ?: $this->root . '/private/certs/cacert.pem',
        ];
        $this->workDir = $this->root . '/storage/s3-bench';
        if (!is_dir($this->workDir)) {
            @mkdir($this->workDir, 0755, true);
        }
    }

    private function client(): S3Client
    {
        $http = ['connect_timeout' => 15, 'timeout' => 600];
        $http['verify'] = is_file($this->cfg['cacert']) ? $this->cfg['cacert'] : true;
        return new S3Client([
            'version' => 'latest',
            'region' => $this->cfg['region'],
            'endpoint' => rtrim($this->cfg['endpoint'], '/'),
            'credentials' => ['key' => $this->cfg['access_key_id'], 'secret' => $this->cfg['access_key_secret']],
            'http' => $http,
            'use_path_style_endpoint' => true,
            'suppress_php_deprecation_warning' => true,
        ]);
    }

    /** @return array<string,string> */
    private function opts(array $argv): array
    {
        $out = [];
        foreach (array_slice($argv, 2) as $arg) {
            if (str_starts_with($arg, '--')) {
                $pos = strpos($arg, '=');
                if ($pos === false) {
                    $out[substr($arg, 2)] = '1';
                } else {
                    $out[substr($arg, 2, $pos - 2)] = substr($arg, $pos + 1);
                }
            }
        }
        return $out;
    }

    private function requireConfig(): void
    {
        foreach (['bucket', 'access_key_id', 'access_key_secret', 'endpoint'] as $k) {
            if (trim((string)$this->cfg[$k]) === '') {
                fwrite(STDERR, "missing config: {$k}\n");
                exit(2);
            }
        }
    }

    private function curlHandle(string $url, array $headers = [], ?callable $write = null): \CurlHandle
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if (is_file($this->cfg['cacert'])) {
            $opts[CURLOPT_CAINFO] = $this->cfg['cacert'];
        }
        curl_setopt_array($ch, $opts);
        if ($write !== null) {
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, $write);
        }
        return $ch;
    }

    private function presign(S3Client $client, string $command, array $args, int $ttl = 900): string
    {
        $cmd = $client->getCommand($command, $args + ['Bucket' => $this->cfg['bucket']]);
        return (string)$client->createPresignedRequest($cmd, '+' . $ttl . ' seconds')->getUri();
    }

    /** 生成确定性内容文件（避免真随机开销） */
    private function makePartFiles(string $key, int $sizeBytes, int $partBytes): array
    {
        $dir = $this->workDir . '/parts_' . sha1($key);
        if (is_dir($dir)) {
            $this->rrmdir($dir);
        }
        mkdir($dir, 0755, true);
        $pattern = str_repeat('CSD-S3-BENCH-' . md5($key) . '-', 1); // 占位避免空块
        $parts = [];
        $remaining = $sizeBytes;
        $index = 0;
        $path = $this->workDir . '/' . sha1($key) . '.bin';
        // 构造一个完整文件供 hash/校验，按 part 切片写出
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('unable to create payload file');
        }
        $block = str_repeat($pattern, (int)ceil(1024 * 1024 / max(1, strlen($pattern))));
        $block = substr($block, 0, 1024 * 1024);
        for ($written = 0; $written < $sizeBytes; $written += 1024 * 1024) {
            $len = min(1024 * 1024, $sizeBytes - $written);
            fwrite($handle, $len === 1024 * 1024 ? $block : substr($block, 0, $len));
        }
        fclose($handle);
        // 写出分片文件
        $in = fopen($path, 'rb');
        if ($in === false) {
            throw new RuntimeException('unable to open payload file');
        }
        for ($offset = 0; $offset < $sizeBytes; $offset += $partBytes) {
            $len = min($partBytes, $sizeBytes - $offset);
            $index++;
            $partPath = $dir . '/part-' . $index . '.bin';
            $out = fopen($partPath, 'wb');
            fseek($in, $offset);
            $left = $len;
            while ($left > 0) {
                $chunk = fread($in, min(1048576, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                fwrite($out, $chunk);
                $left -= strlen($chunk);
            }
            fclose($out);
            $parts[] = ['number' => $index, 'path' => $partPath, 'size' => $len, 'offset' => $offset];
        }
        fclose($in);
        return ['file' => $path, 'md5' => md5_file($path), 'size' => $sizeBytes, 'parts' => $parts, 'dir' => $dir];
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }

    private function deleteObject(S3Client $client, string $key): void
    {
        try {
            $client->deleteObject(['Bucket' => $this->cfg['bucket'], 'Key' => $key]);
        } catch (Throwable $e) {
            fwrite(STDERR, "cleanup delete failed {$key}: {$e->getMessage()}\n");
        }
    }

    /** multipart 上传（SDK 直传，可指定并发） */
    private function multipartUpload(S3Client $client, string $key, array $payload, int $concurrency, string $mode): array
    {
        $initStart = microtime(true);
        $mp = $client->createMultipartUpload(['Bucket' => $this->cfg['bucket'], 'Key' => $key]);
        $uploadId = (string)$mp['UploadId'];
        $initMs = (microtime(true) - $initStart) * 1000;
        $partTimes = [];
        $parts = [];
        $errors = [];
        $t0 = microtime(true);
        try {
            if ($mode === 'presign') {
                $pending = [];
                $respHeaders = [];
                $mh = curl_multi_init();
                $queue = $payload['parts'];
                $idx = 0;
                $done = 0;
                $total = count($queue);
                $max = max(1, $concurrency);
                while ($done < $total || $pending) {
                    while ($idx < $total && count($pending) < $max) {
                        $p = $queue[$idx++];
                        $url = $this->presign($client, 'UploadPart', [
                            'Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => $p['number'],
                        ]);
                        $start = microtime(true);
                        $fh = fopen($p['path'], 'rb');
                        $ch = $this->curlHandle($url, ['Content-Length: ' . $p['size']], static function ($ch, $data) { return strlen($data); });
                        $id = (int)$ch;
                        $respHeaders[$id] = '';
                        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, $hdr) use (&$respHeaders, $id): int {
                            $respHeaders[$id] .= $hdr;
                            return strlen($hdr);
                        });
                        curl_setopt($ch, CURLOPT_UPLOAD, true);
                        curl_setopt($ch, CURLOPT_INFILE, $fh);
                        curl_setopt($ch, CURLOPT_INFILESIZE, $p['size']);
                        curl_multi_add_handle($mh, $ch);
                        $pending[$id] = ['ch' => $ch, 'fh' => $fh, 'part' => $p, 'start' => $start];
                    }
                    do {
                        $status = curl_multi_exec($mh, $running);
                        if ($running) {
                            curl_multi_select($mh, 1.0);
                        }
                    } while ($running && $status === CURLM_OK);
                    while (($info = curl_multi_info_read($mh)) !== false) {
                        $ch = $info['handle'];
                        $id = (int)$ch;
                        $meta = $pending[$id] ?? null;
                        if ($meta === null) {
                            continue;
                        }
                        unset($pending[$id]);
                        $done++;
                        $body = (string)curl_multi_getcontent($ch);
                        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                        $elapsed = microtime(true) - $meta['start'];
                        $partTimes[] = ['part' => $meta['part']['number'], 'ms' => round($elapsed * 1000, 1), 'http' => $code];
                        if ($code >= 200 && $code < 300) {
                            $etag = '';
                            if (preg_match('/^ETag:\s*"?([^"\r\n]+)"?/mi', $respHeaders[$id] ?? '', $m)) {
                                $etag = $m[1];
                            }
                            if ($etag === '') {
                                $errors[] = ['part' => $meta['part']['number'], 'http' => $code, 'error' => 'missing ETag'];
                            } else {
                                $parts[] = ['PartNumber' => $meta['part']['number'], 'ETag' => $etag];
                            }
                        } else {
                            $errors[] = ['part' => $meta['part']['number'], 'http' => $code, 'body' => substr($body, 0, 300)];
                        }
                        @fclose($meta['fh']);
                        curl_multi_remove_handle($mh, $ch);
                        curl_close($ch);
                    }
                }
                curl_multi_close($mh);
                if ($errors) {
                    throw new RuntimeException('presigned part upload failed: ' . json_encode($errors));
                }
                usort($parts, static fn ($a, $b) => $a['PartNumber'] <=> $b['PartNumber']);
            } else {
                $commands = [];
                $startTimes = [];
                $handles = [];
                foreach ($payload['parts'] as $p) {
                    $pn = (int)$p['number'];
                    $handles[$pn] = fopen($p['path'], 'rb');
                    $commands[$pn] = $client->getCommand('UploadPart', [
                        'Bucket' => $this->cfg['bucket'], 'Key' => $key, 'UploadId' => $uploadId,
                        'PartNumber' => $pn, 'Body' => $handles[$pn],
                    ]);
                }
                $pool = new CommandPool($client, $commands, [
                    'concurrency' => max(1, $concurrency),
                    'preserve_iterator_keys' => true,
                    'before' => static function ($cmd, $key) use (&$startTimes): void {
                        $startTimes[(int)$key] = microtime(true);
                    },
                    'fulfilled' => static function ($result, $key) use (&$parts, &$partTimes, &$startTimes, &$handles): void {
                        $pn = (int)$key;
                        $st = $startTimes[$pn] ?? microtime(true);
                        $partTimes[] = ['part' => $pn, 'ms' => round((microtime(true) - $st) * 1000, 1), 'http' => 200];
                        $parts[] = ['PartNumber' => $pn, 'ETag' => (string)$result['ETag']];
                        if (isset($handles[$pn]) && is_resource($handles[$pn])) {
                            @fclose($handles[$pn]);
                        }
                    },
                    'rejected' => static function ($reason, $key) use (&$errors, &$partTimes, &$startTimes, &$handles): void {
                        $pn = (int)$key;
                        $st = $startTimes[$pn] ?? microtime(true);
                        $partTimes[] = ['part' => $pn, 'ms' => round((microtime(true) - $st) * 1000, 1), 'http' => 0];
                        $errors[] = ['part' => $pn, 'error' => (string)$reason];
                        if (isset($handles[$pn]) && is_resource($handles[$pn])) {
                            @fclose($handles[$pn]);
                        }
                    },
                ]);
                $pool->promise()->wait();
                foreach ($handles as $h) {
                    if (is_resource($h)) {
                        @fclose($h);
                    }
                }
                if ($errors) {
                    throw new RuntimeException('sdk part upload failed: ' . json_encode($errors));
                }
                usort($parts, static fn ($a, $b) => $a['PartNumber'] <=> $b['PartNumber']);
            }
            $uploadSec = microtime(true) - $t0;
            $completeStart = microtime(true);
            $client->completeMultipartUpload([
                'Bucket' => $this->cfg['bucket'], 'Key' => $key, 'UploadId' => $uploadId,
                'MultipartUpload' => ['Parts' => $parts],
            ]);
            $completeMs = (microtime(true) - $completeStart) * 1000;
            return [
                'ok' => true,
                'init_ms' => round($initMs, 1),
                'complete_ms' => round($completeMs, 1),
                'upload_sec' => round($uploadSec, 3),
                'upload_mb_s' => round(($payload['size'] / 1048576) / max(0.001, $uploadSec), 3),
                'parts' => $partTimes,
                'part_count' => count($parts),
            ];
        } catch (Throwable $e) {
            try {
                $client->abortMultipartUpload(['Bucket' => $this->cfg['bucket'], 'Key' => $key, 'UploadId' => $uploadId]);
            } catch (Throwable $ignore) {
            }
            return ['ok' => false, 'error' => $e->getMessage(), 'parts' => $partTimes];
        }
    }

    /** 直连预签名下载到 sink，计算 md5 */
    private function directDownload(S3Client $client, string $key, array $headers = []): array
    {
        $url = $this->presign($client, 'GetObject', ['Key' => $key]);
        $hash = hash_init('md5');
        $bytes = 0;
        $ch = $this->curlHandle($url, $headers, static function ($ch, $data) use (&$bytes, $hash): int {
            $len = strlen($data);
            $bytes += $len;
            hash_update($hash, $data);
            return $len;
        });
        $t = microtime(true);
        $ok = curl_exec($ch);
        $elapsed = microtime(true) - $t;
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [
            'ok' => $ok !== false && $code >= 200 && $code < 300,
            'http' => $code,
            'bytes' => $bytes,
            'md5' => hash_final($hash),
            'sec' => round($elapsed, 3),
            'mb_s' => round(($bytes / 1048576) / max(0.001, $elapsed), 3),
            'error' => $err,
        ];
    }

    private function verifyRangeMd5(S3Client $client, string $key, int $size, int $concurrency): string
    {
        $body = $this->rangeDownloadBody($client, $key, $size, $concurrency);
        return md5($body);
    }

    private function rangeDownloadBody(S3Client $client, string $key, int $size, int $concurrency): string
    {
        $chunk = (int)ceil($size / max(1, $concurrency));
        $mh = curl_multi_init();
        $pending = [];
        $parts = [];
        for ($start = 0; $start < $size; $start += $chunk) {
            $end = min($size - 1, $start + $chunk - 1);
            $idx = count($pending);
            $url = $this->presign($client, 'GetObject', ['Key' => $key]);
            $parts[$idx] = '';
            $ch = $this->curlHandle($url, ['Range: bytes=' . $start . '-' . $end], static function ($ch, $data) use (&$parts, $idx): int {
                $parts[$idx] .= $data;
                return strlen($data);
            });
            curl_multi_add_handle($mh, $ch);
            $pending[(int)$ch] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        foreach ($pending as $ch) {
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        ksort($parts);
        return implode('', $parts);
    }

    private function rangeDownload(S3Client $client, string $key, int $size, int $concurrency): array
    {
        $ranges = [];
        $chunk = (int)ceil($size / max(1, $concurrency));
        for ($start = 0; $start < $size; $start += $chunk) {
            $end = min($size - 1, $start + $chunk - 1);
            $ranges[] = ['start' => $start, 'end' => $end];
        }
        $mh = curl_multi_init();
        $pending = [];
        $t0 = microtime(true);
        $bytes = 0;
        $errors = [];
        $hashes = [];
        foreach ($ranges as $i => $range) {
            $url = $this->presign($client, 'GetObject', ['Key' => $key]);
            $hash = hash_init('md5');
            $hashes[$i] = $hash;
            $ch = $this->curlHandle($url, ['Range: bytes=' . $range['start'] . '-' . $range['end']], static function ($ch, $data) use (&$bytes, $hashes, $i): int {
                $len = strlen($data);
                $bytes += $len;
                hash_update($hashes[$i], $data);
                return $len;
            });
            curl_multi_add_handle($mh, $ch);
            $pending[(int)$ch] = ['ch' => $ch, 'i' => $i, 'range' => $range, 'start' => microtime(true)];
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        while (($info = curl_multi_info_read($mh)) !== false) {
            $ch = $info['handle'];
            $id = (int)$ch;
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($code < 200 || $code >= 300) {
                $errors[] = ['range' => $pending[$id]['range'] ?? null, 'http' => $code];
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        $elapsed = microtime(true) - $t0;
        return [
            'ok' => empty($errors) && $bytes === $size,
            'bytes' => $bytes,
            'ranges' => count($ranges),
            'sec' => round($elapsed, 3),
            'mb_s' => round(($bytes / 1048576) / max(0.001, $elapsed), 3),
            'errors' => $errors,
        ];
    }

    public function run(): void
    {
        global $argv;
        $cmd = (string)($argv[1] ?? 'help');
        $opts = $this->opts($argv);
        if ($cmd === 'help') {
            echo "commands: probe | upload --size=20 --part=5 --concurrency=4 --mode=sdk|presign | download --key=... --concurrency=1 | proxy-download --key=... | cleanup\n";
            return;
        }
        $this->requireConfig();
        $client = $this->client();
        switch ($cmd) {
            case 'probe':
                $res = $client->listBuckets();
                $names = [];
                foreach ($res['Buckets'] ?? [] as $b) {
                    $names[] = $b['Name'];
                }
                echo json_encode(['ok' => true, 'endpoint' => $this->cfg['endpoint'], 'bucket' => $this->cfg['bucket'], 'buckets' => $names], JSON_UNESCAPED_UNICODE) . "\n";
                return;
            case 'upload':
                $size = max(1, (int)($opts['size'] ?? 20)) * 1048576;
                $part = max(5, (int)($opts['part'] ?? 5)) * 1048576;
                $concurrency = max(1, (int)($opts['concurrency'] ?? 4));
                $mode = (string)($opts['mode'] ?? 'sdk');
                $key = (string)($opts['key'] ?? ('_bench/up-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.bin'));
                $payload = $this->makePartFiles($key, $size, $part);
                try {
                    $up = $this->multipartUpload($client, $key, $payload, $concurrency, $mode);
                    $down = null;
                    if (!empty($opts['download'])) {
                        $modeDl = (string)$opts['download'];
                        if ($modeDl === 'both') {
                            $down = [
                                'direct' => $this->directDownload($client, $key),
                                'range' => $this->rangeDownload($client, $key, $size, max(1, (int)($opts['dl-concurrency'] ?? $concurrency))),
                            ];
                            $down['direct']['md5_match'] = ($down['direct']['md5'] ?? '') === $payload['md5'];
                            $down['range']['md5_match'] = $this->verifyRangeMd5($client, $key, $size, max(1, (int)($opts['dl-concurrency'] ?? $concurrency))) === $payload['md5'];
                        } else {
                            $down = ($modeDl === 'range')
                                ? $this->rangeDownload($client, $key, $size, max(1, (int)($opts['dl-concurrency'] ?? $concurrency)))
                                : $this->directDownload($client, $key);
                            $down['md5_match'] = ($down['md5'] ?? '') === $payload['md5'];
                        }
                    }
                    echo json_encode([
                        'cmd' => 'upload', 'size_mb' => $size / 1048576, 'part_mb' => $part / 1048576,
                        'concurrency' => $concurrency, 'mode' => $mode, 'key' => $key,
                        'upload' => $up, 'download' => $down,
                    ], JSON_UNESCAPED_UNICODE) . "\n";
                } finally {
                    if (empty($opts['keep'])) {
                        $this->deleteObject($client, $key);
                    }
                    $this->rrmdir($payload['dir']);
                    @unlink($payload['file']);
                }
                return;
            case 'multifile':
                $files = max(1, (int)($opts['files'] ?? 4));
                $size = max(1, (int)($opts['size'] ?? 10)) * 1048576;
                $mode = (string)($opts['mode'] ?? 'presign');
                $concurrency = max(1, (int)($opts['concurrency'] ?? $files));
                $stamp = date('Ymd-His') . '-' . bin2hex(random_bytes(2));
                $keys = [];
                $payloads = [];
                for ($i = 1; $i <= $files; $i++) {
                    $key = "_bench/mf-{$stamp}-{$i}.bin";
                    $keys[$i] = $key;
                    $payloads[$i] = $this->makePartFiles($key, $size, $size);
                }
                try {
                    // ---- 并发上传 ----
                    $upTimes = [];
                    $upErrors = [];
                    $upStart = microtime(true);
                    if ($mode === 'presign') {
                        $mh = curl_multi_init();
                        $pending = [];
                        foreach ($keys as $i => $key) {
                            $url = $this->presign($client, 'PutObject', ['Key' => $key]);
                            $p = $payloads[$i];
                            $fh = fopen($p['file'], 'rb');
                            $ch = $this->curlHandle($url, ['Content-Length: ' . $size, 'Content-Type: application/octet-stream'], static function ($ch, $data) { return strlen($data); });
                            curl_setopt($ch, CURLOPT_UPLOAD, true);
                            curl_setopt($ch, CURLOPT_INFILE, $fh);
                            curl_setopt($ch, CURLOPT_INFILESIZE, $size);
                            curl_multi_add_handle($mh, $ch);
                            $pending[(int)$ch] = ['ch' => $ch, 'fh' => $fh, 'i' => $i, 'start' => microtime(true)];
                        }
                        do {
                            $status = curl_multi_exec($mh, $running);
                            if ($running) {
                                curl_multi_select($mh, 1.0);
                            }
                        } while ($running && $status === CURLM_OK);
                        while (($info = curl_multi_info_read($mh)) !== false) {
                            $ch = $info['handle'];
                            $id = (int)$ch;
                            $meta = $pending[$id] ?? null;
                            if ($meta === null) {
                                continue;
                            }
                            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                            $upTimes[$meta['i']] = round((microtime(true) - $meta['start']) * 1000, 1);
                            if ($code < 200 || $code >= 300) {
                                $upErrors[$meta['i']] = $code;
                            }
                            @fclose($meta['fh']);
                            curl_multi_remove_handle($mh, $ch);
                            curl_close($ch);
                        }
                        curl_multi_close($mh);
                    } else {
                        $commands = [];
                        $handles = [];
                        $starts = [];
                        foreach ($keys as $i => $key) {
                            $handles[$i] = fopen($payloads[$i]['file'], 'rb');
                            $commands[$i] = $client->getCommand('PutObject', [
                                'Bucket' => $this->cfg['bucket'], 'Key' => $key,
                                'Body' => $handles[$i], 'ContentType' => 'application/octet-stream',
                            ]);
                        }
                        $pool = new CommandPool($client, $commands, [
                            'concurrency' => $concurrency,
                            'preserve_iterator_keys' => true,
                            'before' => static function ($cmd, $key) use (&$starts): void {
                                $starts[(int)$key] = microtime(true);
                            },
                            'fulfilled' => static function ($result, $key) use (&$upTimes, &$starts): void {
                                $upTimes[(int)$key] = round((microtime(true) - ($starts[(int)$key] ?? microtime(true))) * 1000, 1);
                            },
                            'rejected' => static function ($reason, $key) use (&$upErrors): void {
                                $upErrors[(int)$key] = (string)$reason;
                            },
                        ]);
                        $pool->promise()->wait();
                        foreach ($handles as $h) {
                            if (is_resource($h)) {
                                @fclose($h);
                            }
                        }
                    }
                    $upSec = microtime(true) - $upStart;

                    // ---- 并发下载 ----
                    $dlStart = microtime(true);
                    $dlTimes = [];
                    $dlBytes = [];
                    $dlErrors = [];
                    $mh = curl_multi_init();
                    $pending = [];
                    $hashes = [];
                    foreach ($keys as $i => $key) {
                        $url = $this->presign($client, 'GetObject', ['Key' => $key]);
                        $hashes[$i] = hash_init('md5');
                        $dlBytes[$i] = 0;
                        $ch = $this->curlHandle($url, [], static function ($ch, $data) use (&$dlBytes, &$hashes, $i): int {
                            $len = strlen($data);
                            $dlBytes[$i] += $len;
                            hash_update($hashes[$i], $data);
                            return $len;
                        });
                        curl_multi_add_handle($mh, $ch);
                        $pending[(int)$ch] = ['ch' => $ch, 'i' => $i, 'start' => microtime(true)];
                    }
                    do {
                        $status = curl_multi_exec($mh, $running);
                        if ($running) {
                            curl_multi_select($mh, 1.0);
                        }
                    } while ($running && $status === CURLM_OK);
                    while (($info = curl_multi_info_read($mh)) !== false) {
                        $ch = $info['handle'];
                        $id = (int)$ch;
                        $meta = $pending[$id] ?? null;
                        if ($meta === null) {
                            continue;
                        }
                        $i = $meta['i'];
                        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                        $dlTimes[$i] = round((microtime(true) - $meta['start']) * 1000, 1);
                        if ($code < 200 || $code >= 300) {
                            $dlErrors[$i] = $code;
                        }
                        curl_multi_remove_handle($mh, $ch);
                        curl_close($ch);
                    }
                    curl_multi_close($mh);
                    $dlSec = microtime(true) - $dlStart;
                    $md5Match = [];
                    foreach ($keys as $i => $key) {
                        $md5Match[$i] = hash_final($hashes[$i]) === $payloads[$i]['md5'];
                    }
                    echo json_encode([
                        'cmd' => 'multifile', 'files' => $files, 'size_mb' => $size / 1048576,
                        'mode' => $mode, 'concurrency' => $concurrency,
                        'upload' => [
                            'ok' => empty($upErrors), 'sec' => round($upSec, 3),
                            'aggregate_mb_s' => round(($files * $size / 1048576) / max(0.001, $upSec), 3),
                            'per_file_ms' => $upTimes, 'errors' => $upErrors,
                        ],
                        'download' => [
                            'ok' => empty($dlErrors) && !in_array(false, $md5Match, true), 'sec' => round($dlSec, 3),
                            'aggregate_mb_s' => round(($files * $size / 1048576) / max(0.001, $dlSec), 3),
                            'per_file_ms' => $dlTimes, 'md5_match' => $md5Match, 'errors' => $dlErrors,
                        ],
                    ], JSON_UNESCAPED_UNICODE) . "\n";
                } finally {
                    if (empty($opts['keep'])) {
                        foreach ($keys as $key) {
                            $this->deleteObject($client, $key);
                        }
                    }
                    foreach ($payloads as $p) {
                        $this->rrmdir($p['dir']);
                        @unlink($p['file']);
                    }
                }
                return;
            case 'download':
                $key = (string)($opts['key'] ?? '');
                if ($key === '') {
                    throw new RuntimeException('--key required');
                }
                $head = $client->headObject(['Bucket' => $this->cfg['bucket'], 'Key' => $key]);
                $size = (int)$head['ContentLength'];
                $concurrency = max(1, (int)($opts['concurrency'] ?? 1));
                $res = $concurrency <= 1
                    ? $this->directDownload($client, $key)
                    : $this->rangeDownload($client, $key, $size, $concurrency);
                echo json_encode(['cmd' => 'download', 'key' => $key, 'size' => $size, 'concurrency' => $concurrency, 'result' => $res], JSON_UNESCAPED_UNICODE) . "\n";
                return;
            case 'proxy-download':
                $key = (string)($opts['key'] ?? '');
                if ($key === '') {
                    throw new RuntimeException('--key required');
                }
                $storage = new \App\Storage\S3Storage([
                    'endpoint' => $this->cfg['endpoint'], 'bucket' => $this->cfg['bucket'],
                    'access_key_id' => $this->cfg['access_key_id'], 'access_key_secret' => $this->cfg['access_key_secret'],
                    'region' => $this->cfg['region'], 'cacert' => is_file($this->cfg['cacert']) ? $this->cfg['cacert'] : '',
                ]);
                $t = microtime(true);
                try {
                    $storage->streamToOutput($key, (int)($opts['chunk'] ?? 8192));
                    $err = '';
                    $ok = true;
                } catch (Throwable $e) {
                    $ok = false;
                    $err = $e->getMessage();
                }
                $elapsed = microtime(true) - $t;
                fwrite(STDERR, json_encode(['ok' => $ok, 'sec' => round($elapsed, 3), 'error' => $err]) . "\n");
                return;
            case 'range-presign':
                // 验证 Range 绑定预签名 URL：精确 Range 206，缺省/扩大/缩小均 403
                $key = (string)($opts['key'] ?? ('_bench/range-' . bin2hex(random_bytes(4)) . '.bin'));
                $body = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
                $client->putObject(['Bucket' => $this->cfg['bucket'], 'Key' => $key, 'Body' => $body]);
                try {
                    $storage = new \App\Storage\S3Storage([
                        'endpoint' => $this->cfg['endpoint'], 'bucket' => $this->cfg['bucket'],
                        'access_key_id' => $this->cfg['access_key_id'], 'access_key_secret' => $this->cfg['access_key_secret'],
                        'region' => $this->cfg['region'],
                    ]);
                    $url = $storage->presignedRangeUrl($key, 0, 9, 300);
                    $cases = [
                        'exact' => ['headers' => ['Range: bytes=0-9'], 'expect_http' => 206, 'expect_body' => '0123456789'],
                        'none' => ['headers' => [], 'expect_http' => 403, 'expect_body' => null],
                        'wide' => ['headers' => ['Range: bytes=0-20'], 'expect_http' => 403, 'expect_body' => null],
                        'subset' => ['headers' => ['Range: bytes=0-4'], 'expect_http' => 403, 'expect_body' => null],
                    ];
                    $out = ['cmd' => 'range-presign', 'key' => $key, 'signed_url_has_range_header' => str_contains($url, 'range'), 'cases' => []];
                    $allOk = true;
                    foreach ($cases as $label => $case) {
                        $ch = $this->curlHandle($url, $case['headers']);
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        $resp = (string)curl_exec($ch);
                        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                        curl_close($ch);
                        $ok = $code === $case['expect_http'] && ($case['expect_body'] === null || $resp === $case['expect_body']);
                        $allOk = $allOk && $ok;
                        $out['cases'][$label] = ['http' => $code, 'ok' => $ok, 'body_prefix' => substr($resp, 0, 40)];
                    }
                    $out['ok'] = $allOk;
                    echo json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
                } finally {
                    $this->deleteObject($client, $key);
                }
                return;
            case 'cleanup':
                $this->cleanup($client);
                return;
            default:
                throw new RuntimeException('unknown command: ' . $cmd);
        }
    }

    private function cleanup(S3Client $client): void
    {
        $prefix = '';
        global $argv;
        foreach (array_slice($argv, 2) as $arg) {
            if (str_starts_with($arg, '--prefix=')) {
                $prefix = substr($arg, 9);
            }
        }
        if ($prefix === '' && !in_array('--all', $argv, true)) {
            $prefix = '_bench/';
        }
        $deleted = 0;
        $aborted = 0;
        $token = null;
        do {
            $args = ['Bucket' => $this->cfg['bucket'], 'MaxKeys' => 1000];
            if ($prefix !== '') {
                $args['Prefix'] = $prefix;
            }
            if ($token !== null) {
                $args['ContinuationToken'] = $token;
            }
            $res = $client->listObjectsV2($args);
            $keys = [];
            foreach ($res['Contents'] ?? [] as $obj) {
                $keys[] = ['Key' => $obj['Key']];
            }
            if ($keys) {
                $client->deleteObjects(['Bucket' => $this->cfg['bucket'], 'Delete' => ['Objects' => $keys, 'Quiet' => true]]);
                $deleted += count($keys);
            }
            $token = !empty($res['IsTruncated']) ? (string)($res['NextContinuationToken'] ?? '') : null;
            if ($token === '') {
                $token = null;
            }
        } while ($token !== null);
        $keyMarker = null;
        $idMarker = null;
        do {
            $args = ['Bucket' => $this->cfg['bucket'], 'MaxUploads' => 1000];
            if ($prefix !== '') {
                $args['Prefix'] = $prefix;
            }
            if ($keyMarker !== null) {
                $args['KeyMarker'] = $keyMarker;
            }
            if ($idMarker !== null) {
                $args['UploadIdMarker'] = $idMarker;
            }
            $res = $client->listMultipartUploads($args);
            foreach ($res['Uploads'] ?? [] as $u) {
                try {
                    $client->abortMultipartUpload(['Bucket' => $this->cfg['bucket'], 'Key' => $u['Key'], 'UploadId' => $u['UploadId']]);
                    $aborted++;
                } catch (Throwable $e) {
                }
            }
            $keyMarker = !empty($res['IsTruncated']) ? (string)($res['NextKeyMarker'] ?? '') : null;
            $idMarker = !empty($res['IsTruncated']) ? (string)($res['NextUploadIdMarker'] ?? '') : null;
        } while ($keyMarker !== null);
        // 清理本地残留
        foreach (glob($this->workDir . '/*') ?: [] as $path) {
            if (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        echo json_encode(['cmd' => 'cleanup', 'deleted' => $deleted, 'aborted_multiparts' => $aborted], JSON_UNESCAPED_UNICODE) . "\n";
    }
}

try {
    (new S3Bench())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}

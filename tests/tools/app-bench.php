<?php
/**
 * 应用级传输压测（第五轮）：用多实例 php -S 模拟 N 个 PHP 工作进程，
 * 验证当前（或新）上传/下载算法在高并发大文件/多文件下的表现。
 *
 * 用法：php tests/tools/app-bench.php <mode> [--workers=4] [--files=4] ...
 * 仅用于开发/测试环境；所有数据带 bench- 前缀并在结束时清理。
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\RecycleBinService;
use App\Storage\StorageManager;
use App\Support\Config;
use App\Support\Database;
use App\Support\RedisClient;

final class AppBench
{
    /** @var array<string,mixed> */
    private array $s3;
    private string $root;
    /** @var array<int,resource> */
    private array $servers = [];
    /** @var array<int,string> */
    private array $ports = [];
    private string $cookie = '';
    private string $uploadToken = '';
    private string $apiToken = '';
    /** @var array<int,string> */
    private array $createdFiles = [];
    /** @var array<string,mixed> */
    private array $userBefore = [];
    private string $logDir;

    public function __construct()
    {
        $this->root = dirname(__DIR__, 2);
        $local = include $this->root . '/private/s3.local.php';
        $this->s3 = is_array($local) ? $local : [];
        // 让基准进程自身也使用同一份 S3 配置（清理对象 / 校验对象时走真实 S3）
        putenv('CSD_S3_ENDPOINT=' . (string)($this->s3['endpoint'] ?? ''));
        putenv('CSD_S3_BUCKET=' . (string)($this->s3['bucket'] ?? ''));
        putenv('CSD_S3_ACCESS_KEY=' . (string)($this->s3['access_key_id'] ?? ''));
        putenv('CSD_S3_SECRET_KEY=' . (string)($this->s3['access_key_secret'] ?? ''));
        putenv('CSD_S3_REGION=' . (string)($this->s3['region'] ?? 'rainyun'));
        putenv('CSD_S3_FORCE=1');
        $this->apiToken = (string)Config::get('api_token', '');
        $this->logDir = $this->root . '/storage/s3-bench/logs';
        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0755, true);
        }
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

    public function run(): void
    {
        global $argv;
        $mode = (string)($argv[1] ?? 'help');
        $opts = $this->opts($argv);
        if ($mode === 'help') {
            echo "modes: baseline-race | baseline-upload | baseline-download | baseline-large | direct-upload | lease-download\n";
            return;
        }
        $workers = max(1, (int)($opts['workers'] ?? 4));
        $workerOffset = (int)($opts['port-offset'] ?? 0);
        $this->prepareState();
        try {
            $this->startServers($workers, $workerOffset);
            $this->login();
            switch ($mode) {
                case 'baseline-race':
                    $this->baselineRace();
                    break;
                case 'baseline-upload':
                    $this->baselineUpload((int)($opts['files'] ?? 4), (int)($opts['size'] ?? 5));
                    break;
                case 'baseline-download':
                    $this->baselineDownload((int)($opts['files'] ?? 4), (int)($opts['downloads'] ?? 8), (int)($opts['size'] ?? 8));
                    break;
                case 'baseline-large':
                    $this->baselineLarge((int)($opts['size'] ?? 20));
                    break;
                case 'direct-upload':
                    $this->directUpload(
                        (int)($opts['files'] ?? 4),
                        (int)($opts['size'] ?? 5),
                        (bool)($opts['verify'] ?? false),
                        (bool)($opts['reverse'] ?? false),
                        (bool)($opts['evil'] ?? false)
                    );
                    break;
                case 'lease-download':
                    $this->leaseDownload(
                        (int)($opts['downloads'] ?? 8),
                        (int)($opts['size'] ?? 5),
                        (bool)($opts['nonvip'] ?? false)
                    );
                    break;
                default:
                    throw new RuntimeException('unknown mode: ' . $mode);
            }
        } finally {
            $this->stopServers();
            $this->cleanup();
        }
    }

    private function prepareState(): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT `capacityed`,`rated`,`vip` FROM `user` WHERE `id` = ?');
        $stmt->execute(['AC2026']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->userBefore = $row ?: ['capacityed' => 0, 'rated' => 0, 'vip' => '1970-01-01 00:00:00'];
        // 清理令牌桶测试键
        try {
            $redis = RedisClient::connection();
            foreach ((array)$redis->keys('csd:dl:lease:*') as $k) {
                $redis->del((string)$k);
            }
        } catch (Throwable $e) {
        }
        try {
            $redis = RedisClient::connection();
            foreach ((array)$redis->keys('sec:rl:*') as $k) {
                $redis->del((string)$k);
            }
            foreach ((array)$redis->keys('csd:upload:*') as $k) {
                $session = json_decode((string)$redis->get((string)$k), true);
                if (is_array($session) && ($session['uid'] ?? '') === 'AC2026') {
                    $redis->del((string)$k);
                }
            }
        } catch (Throwable $e) {
        }
        // 清理上次残留的 bench- 文件
        $this->cleanupBenchFiles();
    }

    private function cleanupBenchFiles(): void
    {
        try {
            $pdo = Database::pdo();
            $rows = $pdo->query("SELECT `id`,`asets` FROM `files` WHERE `froms` = 'AC2026' AND `names` LIKE 'bench-%'")->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                StorageManager::deleteRecord((string)$row['asets']);
                $pdo->prepare('DELETE FROM `files` WHERE `id` = ?')->execute([(string)$row['id']]);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'cleanupBenchFiles: ' . $e->getMessage() . "\n");
        }
    }

    private function cleanup(): void
    {
        foreach ($this->createdFiles as $id) {
            $stmt = Database::pdo()->prepare('SELECT `id`,`asets` FROM `files` WHERE `id` = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row) {
                StorageManager::deleteRecord((string)$row['asets']);
                Database::pdo()->prepare('DELETE FROM `files` WHERE `id` = ?')->execute([$id]);
            }
        }
        $this->cleanupBenchFiles();
        try {
            $stmt = Database::pdo()->prepare('UPDATE `user` SET `capacityed` = ?, `rated` = ?, `vip` = ? WHERE `id` = ?');
            $stmt->execute([
                (float)($this->userBefore['capacityed'] ?? 0),
                (float)($this->userBefore['rated'] ?? 0),
                (string)($this->userBefore['vip'] ?? '1970-01-01 00:00:00'),
                'AC2026',
            ]);
            $redis = RedisClient::connection();
            $redis->del('csd:quota:reserved:AC2026');
            foreach ((array)$redis->keys('sec:rl:*') as $k) {
                $redis->del((string)$k);
            }
        } catch (Throwable $e) {
        }
    }

    private function startServers(int $workers, int $offset = 0): void
    {
        $base = 18200 + $offset;
        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['CSD_S3_ENDPOINT'] = (string)$this->s3['endpoint'];
        $env['CSD_S3_BUCKET'] = (string)$this->s3['bucket'];
        $env['CSD_S3_ACCESS_KEY'] = (string)$this->s3['access_key_id'];
        $env['CSD_S3_SECRET_KEY'] = (string)$this->s3['access_key_secret'];
        $env['CSD_S3_REGION'] = (string)($this->s3['region'] ?? 'rainyun');
        $env['CSD_S3_FORCE'] = '1';
        $env['CSD_ENV'] = 'testing';
        for ($i = 0; $i < $workers; $i++) {
            $port = $base + $i;
            $this->ports[] = $port;
            $log = $this->logDir . '/server-' . $port . '.log';
            $cmd = [PHP_BINARY, '-d', 'max_execution_time=0', '-d', 'memory_limit=256M', '-S', '127.0.0.1:' . $port, '-t', $this->root . '/public', $this->root . '/tests/e2e/router.php'];
            $desc = [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
            $proc = proc_open($cmd, $desc, $pipes, $this->root, $env);
            if (!is_resource($proc)) {
                throw new RuntimeException('failed to start server on port ' . $port);
            }
            @fclose($pipes[0] ?? null);
            $this->servers[$port] = $proc;
        }
        foreach ($this->ports as $port) {
            $ready = false;
            for ($i = 0; $i < 60; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if (is_resource($fp)) {
                    fclose($fp);
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            if (!$ready) {
                throw new RuntimeException('server port not ready: ' . $port);
            }
        }
    }

    private function stopServers(): void
    {
        foreach ($this->servers as $port => $proc) {
            @proc_terminate($proc);
            @proc_close($proc);
            unset($this->servers[$port]);
        }
    }

    /** 简单 HTTP 请求 */
    private function request(string $method, string $url, array $headers = [], ?string $body = null, ?callable $sink = null): array
    {
        $respHeaders = [];
        $ch = curl_init($url);
        $reqHeaders = $headers;
        if ($this->cookie !== '' && !$this->hasHeader($reqHeaders, 'cookie')) {
            $reqHeaders[] = 'Cookie: ' . $this->cookie;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => $sink === null,
            CURLOPT_HTTPHEADER => $reqHeaders,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $respHeaders[$name] = trim(substr($line, $pos + 1));
                }
                $respHeaders['_raw'][] = rtrim($line, "\r\n");
                return strlen($line);
            },
        ]);
        if ($sink !== null) {
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, $sink);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $t = microtime(true);
        $res = curl_exec($ch);
        $elapsed = microtime(true) - $t;
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [
            'code' => $code,
            'body' => is_string($res) ? $res : '',
            'err' => $err,
            'elapsed_ms' => round($elapsed * 1000, 1),
            'headers' => $respHeaders,
        ];
    }

    /** @param array<int,string> $headers */
    private function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $h) {
            if (stripos($h, $name . ':') === 0) {
                return true;
            }
        }
        return false;
    }

    private function login(): void
    {
        $url = $this->baseUrl(0) . '/calllog.php';
        $body = http_build_query([
            'token' => $this->apiToken,
            'account2' => 'archivist',
            'password2' => 'demo-only',
        ]);
        $res = $this->request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], $body);
        if ($res['code'] !== 200) {
            throw new RuntimeException('login failed: ' . $res['code'] . ' ' . substr($res['body'], 0, 200));
        }
        $cookies = [];
        foreach ((array)($res['headers']['_raw'] ?? []) as $line) {
            if (stripos($line, 'Set-Cookie:') === 0) {
                $pair = trim(substr($line, 11));
                $semi = strpos($pair, ';');
                if ($semi !== false) {
                    $pair = substr($pair, 0, $semi);
                }
                if (str_contains($pair, '=')) {
                    [$k] = explode('=', $pair, 2);
                    $cookies[$k] = $pair;
                }
            }
        }
        if (!isset($cookies['PHPSESSID'])) {
            throw new RuntimeException('login did not set PHPSESSID');
        }
        $this->cookie = implode('; ', array_values($cookies));
        $page = $this->request('GET', $this->baseUrl(0) . '/console/upload.php');
        if ($page['code'] !== 200 || !preg_match('/_session_token_encdio\s*=\s*("(?:[^"\\\\]|\\\\.)*")/', $page['body'], $m)) {
            throw new RuntimeException('unable to extract upload token, status=' . $page['code']);
        }
        $decoded = json_decode($m[1], true);
        $this->uploadToken = is_string($decoded) ? $decoded : '';
        if ($this->uploadToken === '') {
            throw new RuntimeException('upload token empty');
        }
    }

    private function baseUrl(int $workerIndex): string
    {
        $port = $this->ports[$workerIndex % count($this->ports)];
        return 'http://127.0.0.1:' . $port;
    }

    /** 生成上传分片请求头与 body */
    private function uploadChunk(int $workerIndex, string $name, string $uploadId, string $body, int $start, int $totalSize, int $chunkIndex = 1): array
    {
        $end = $start + strlen($body) - 1;
        $headers = [
            'Content-Type: application/octet-stream; charset=ISO-8859-1',
            'Expect:',
            'Content-Range: bytes ' . $start . '-' . $end . '/' . $totalSize,
            'X-File-Type: text/plain',
            'X-File-Name: ' . rawurlencode($name),
            'x-file-token-s: ' . $this->uploadToken,
            'x-file-token-e: AC2026',
            'x-file-password: null',
            'x-file-chunkindex: ' . $chunkIndex,
            'x-file-totalchunks: ' . (int)ceil($totalSize / (5 * 1024 * 1024)),
            'x-file-uploadid: ' . rawurlencode($uploadId),
            'x-file-sizeall: ' . $totalSize,
            'x-file-dicid: /',
        ];
        return $headers;
    }

    /** 通过当前 /upload/ 协议上传一个文件（分片串行） */
    private function uploadFileVia(int $workerIndex, string $name, string $content, int $chunkSize = 5 * 1024 * 1024): array
    {
        $uploadId = 'bench-' . bin2hex(random_bytes(6));
        $total = strlen($content);
        $chunks = [];
        $t0 = microtime(true);
        $success = true;
        $lastResp = '';
        for ($start = 0, $idx = 1; $start < $total; $start += $chunkSize, $idx++) {
            $part = substr($content, $start, $chunkSize);
            $headers = $this->uploadChunk($workerIndex, $name, $uploadId, $part, $start, $total, $idx);
            $t = microtime(true);
            $res = $this->request('POST', $this->baseUrl($workerIndex) . '/upload/', $headers, $part);
            $chunks[] = ['index' => $idx, 'ms' => round((microtime(true) - $t) * 1000, 1), 'code' => $res['code'], 'body' => substr($res['body'], 0, 200)];
            $decoded = json_decode($res['body'], true);
            $lastResp = $res['body'];
            if (!is_array($decoded) || empty($decoded['success'])) {
                $success = false;
                break;
            }
        }
        $row = $this->findFile($name);
        if ($row !== null) {
            $this->createdFiles[] = (string)$row['id'];
        }
        return [
            'ok' => $success && $row !== null,
            'name' => $name,
            'total_ms' => round((microtime(true) - $t0) * 1000, 1),
            'chunks' => $chunks,
            'file_id' => $row['id'] ?? null,
            'enc_id' => $row ? \App\Support\Crypto::encodeId((string)$row['id']) : null,
            'last' => substr($lastResp, 0, 300),
        ];
    }

    private function findFile(string $name): ?array
    {
        $stmt = Database::pdo()->prepare("SELECT * FROM `files` WHERE `froms` = 'AC2026' AND `names` = ? ORDER BY `timei` DESC LIMIT 1");
        $stmt->execute([$name]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function makeContent(int $mb): string
    {
        $unit = str_repeat('CSD-BENCH-DATA-' . md5((string)$mb) . '-', 2000);
        $block = substr(str_repeat($unit, (int)ceil(1048576 / strlen($unit))), 0, 1048576);
        $out = '';
        for ($i = 0; $i < $mb; $i++) {
            $out .= $block;
        }
        return $out;
    }

    private function probeControl(array $ports): array
    {
        // 用 curl_multi 探测控制面响应延迟（GET /api-docs.php）
        $mh = curl_multi_init();
        $handles = [];
        foreach ($ports as $port) {
            $ch = curl_init('http://127.0.0.1:' . $port . '/api-docs.php');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 0,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[(int)$ch] = ['ch' => $ch, 'port' => $port, 'start' => microtime(true)];
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.5);
            }
        } while ($running && $status === CURLM_OK);
        $out = [];
        while (($info = curl_multi_info_read($mh)) !== false) {
            $ch = $info['handle'];
            $id = (int)$ch;
            $meta = $handles[$id] ?? null;
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $out[] = ['port' => $meta['port'] ?? 0, 'code' => $code, 'ms' => round((microtime(true) - ($meta['start'] ?? microtime(true))) * 1000, 1)];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    private function baselineRace(): void
    {
        $size = (int)ceil(15 * 1048576);
        $content = $this->makeContent(15);
        $name = 'bench-race-' . bin2hex(random_bytes(3)) . '.txt';
        $uploadId = 'bench-race-' . bin2hex(random_bytes(4));
        $chunk = 5 * 1024 * 1024;
        // chunk 1 先同步建立会话
        $p1 = substr($content, 0, $chunk);
        $h1 = $this->uploadChunk(0, $name, $uploadId, $p1, 0, $size, 1);
        $r1 = $this->request('POST', $this->baseUrl(0) . '/upload/', $h1, $p1);
        // chunk 2/3 并发到两个不同 worker
        $mh = curl_multi_init();
        $pending = [];
        foreach ([2 => $chunk, 3 => 2 * $chunk] as $idx => $start) {
            $part = substr($content, $start, $chunk);
            $headers = $this->uploadChunk($idx, $name, $uploadId, $part, $start, $size, $idx);
            $ch = curl_init($this->baseUrl($idx) . '/upload/');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $part,
                CURLOPT_HTTPHEADER => array_merge($headers, ['Cookie: ' . $this->cookie]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 0,
            ]);
            curl_multi_add_handle($mh, $ch);
            $pending[(int)$ch] = ['ch' => $ch, 'idx' => $idx, 'start' => microtime(true)];
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.5);
            }
        } while ($running && $status === CURLM_OK);
        $results = [1 => ['idx' => 1, 'code' => $r1['code'], 'ms' => $r1['elapsed_ms'], 'body' => $r1['body']]];
        while (($info = curl_multi_info_read($mh)) !== false) {
            $ch = $info['handle'];
            $id = (int)$ch;
            $meta = $pending[$id] ?? null;
            $body = (string)curl_multi_getcontent($ch);
            $results[(int)($meta['idx'] ?? 0)] = [
                'idx' => $meta['idx'] ?? 0, 'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'ms' => round((microtime(true) - ($meta['start'] ?? microtime(true))) * 1000, 1), 'body' => $body,
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        ksort($results);
        foreach ($results as $k => $r) {
            $decoded = json_decode($r['body'], true);
            $results[$k]['json'] = is_array($decoded) ? $decoded : null;
        }
        $row = $this->findFile($name);
        if ($row !== null) {
            $this->createdFiles[] = (string)$row['id'];
        }
        $storageSize = null;
        if ($row !== null) {
            $storageSize = StorageManager::sizeOfRecord((string)$row['asets']);
        }
        echo json_encode([
            'mode' => 'baseline-race', 'file' => $name, 'size' => $size,
            'chunks' => $results, 'db_row_created' => $row !== null,
            'db_sizes_mb' => $row['sizes'] ?? null, 'storage_exists' => $storageSize !== null,
            'storage_size_bytes' => $storageSize,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private function baselineUpload(int $files, int $sizeMb): void
    {
        $size = $sizeMb * 1048576;
        $content = $this->makeContent($sizeMb);
        $names = [];
        for ($i = 1; $i <= $files; $i++) {
            $names[$i] = 'bench-up-' . $i . '-' . bin2hex(random_bytes(3)) . '.txt';
        }
        // 并发上传：每个文件一个请求（每个 worker 一个 5MB 分片），并同时探测各端口控制面
        $mh = curl_multi_init();
        $pending = [];
        foreach ($names as $i => $name) {
            $part = substr($content, 0, min($size, 5 * 1024 * 1024));
            $uploadId = 'bench-up-' . $i . '-' . bin2hex(random_bytes(5));
            $headers = $this->uploadChunk($i - 1, $name, $uploadId, $part, 0, $size, 1);
            $ch = curl_init($this->baseUrl($i - 1) . '/upload/');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $part,
                CURLOPT_HTTPHEADER => array_merge($headers, ['Cookie: ' . $this->cookie]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 0,
            ]);
            curl_multi_add_handle($mh, $ch);
            $pending[(int)$ch] = ['ch' => $ch, 'i' => $i, 'name' => $name, 'start' => microtime(true)];
        }
        // 等 1.5s 让所有 worker 进入 S3 上传（排除请求体传输/Expect 窗口）
        $probeStart = microtime(true);
        while (microtime(true) - $probeStart < 1.5) {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
        }
        // 探测每个 worker 控制面：在 worker 被长请求占满时应排队
        $probeHandles = [];
        foreach ($this->ports as $idx => $port) {
            $pch = curl_init('http://127.0.0.1:' . $port . '/api-docs.php');
            curl_setopt_array($pch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 0]);
            curl_multi_add_handle($mh, $pch);
            $probeHandles[(int)$pch] = ['ch' => $pch, 'port' => $port, 'start' => microtime(true)];
        }
        $uploads = [];
        $probes = [];
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.2);
            }
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                $id = (int)$ch;
                if (isset($pending[$id])) {
                    $meta = $pending[$id];
                    unset($pending[$id]);
                    $body = (string)curl_multi_getcontent($ch);
                    $json = json_decode($body, true);
                    $uploads[$meta['i']] = [
                        'name' => $meta['name'], 'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                        'ms' => round((microtime(true) - $meta['start']) * 1000, 1),
                        'ok' => is_array($json) && !empty($json['success']), 'body' => substr($body, 0, 200),
                    ];
                    $row = $this->findFile($meta['name']);
                    if ($row !== null) {
                        $this->createdFiles[] = (string)$row['id'];
                    }
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                } elseif (isset($probeHandles[$id])) {
                    $meta = $probeHandles[$id];
                    unset($probeHandles[$id]);
                    $probes[] = [
                        'port' => $meta['port'], 'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                        'ms' => round((microtime(true) - $meta['start']) * 1000, 1),
                    ];
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                }
            }
        } while ($running);
        curl_multi_close($mh);
        ksort($uploads);
        echo json_encode([
            'mode' => 'baseline-upload', 'workers' => count($this->ports), 'files' => $files,
            'size_mb_each' => $sizeMb, 'uploads' => array_values($uploads), 'control_probes' => $probes,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private function baselineDownload(int $files, int $downloads, int $sizeMb): void
    {
        $content = $this->makeContent($sizeMb);
        $md5 = md5($content);
        $name = 'bench-dl-' . bin2hex(random_bytes(3)) . '.txt';
        $up = $this->uploadFileVia(0, $name, $content);
        if (!$up['ok'] || $up['enc_id'] === null) {
            echo json_encode(['mode' => 'baseline-download', 'error' => 'upload failed', 'upload' => $up], JSON_UNESCAPED_UNICODE) . "\n";
            return;
        }
        $encId = rawurlencode((string)$up['enc_id']);
        $mh = curl_multi_init();
        $pending = [];
        $hashes = [];
        $bytes = [];
        $dlStart = microtime(true);
        for ($i = 0; $i < $downloads; $i++) {
            $port = $this->ports[$i % count($this->ports)];
            $hashes[$i] = hash_init('md5');
            $bytes[$i] = 0;
            $ch = curl_init('http://127.0.0.1:' . $port . '/files/?' . $encId);
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie],
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_WRITEFUNCTION => static function ($ch, $data) use (&$bytes, &$hashes, $i): int {
                    $len = strlen($data);
                    $bytes[$i] += $len;
                    hash_update($hashes[$i], $data);
                    return $len;
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $pending[(int)$ch] = ['ch' => $ch, 'i' => $i, 'port' => $port, 'start' => microtime(true)];
        }
        // 先推进 0.5s 让下载真正进入控制器开始占用 worker，再探测控制面
        $pre = microtime(true);
        while (microtime(true) - $pre < 0.5) {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
        }
        $probeHandles = [];
        foreach ($this->ports as $port) {
            $pch = curl_init('http://127.0.0.1:' . $port . '/api-docs.php');
            curl_setopt_array($pch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 0]);
            curl_multi_add_handle($mh, $pch);
            $probeHandles[(int)$pch] = ['ch' => $pch, 'port' => $port, 'start' => microtime(true)];
        }
        $done = [];
        $probes = [];
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.2);
            }
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                $id = (int)$ch;
                if (isset($pending[$id])) {
                    $meta = $pending[$id];
                    unset($pending[$id]);
                    $i = $meta['i'];
                    $done[$i] = [
                        'i' => $i, 'port' => $meta['port'], 'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                        'ms' => round((microtime(true) - $meta['start']) * 1000, 1), 'bytes' => $bytes[$i],
                        'md5_match' => hash_final($hashes[$i]) === $md5,
                    ];
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                } elseif (isset($probeHandles[$id])) {
                    $meta = $probeHandles[$id];
                    unset($probeHandles[$id]);
                    $probes[] = [
                        'port' => $meta['port'], 'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                        'ms' => round((microtime(true) - $meta['start']) * 1000, 1),
                    ];
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                }
            }
        } while ($running);
        curl_multi_close($mh);
        $totalSec = microtime(true) - $dlStart;
        ksort($done);
        echo json_encode([
            'mode' => 'baseline-download', 'workers' => count($this->ports), 'downloads' => $downloads,
            'file_size_mb' => $sizeMb, 'file_mb' => round($bytes[0] / 1048576, 3),
            'total_sec' => round($totalSec, 3),
            'aggregate_mb_s' => round(($downloads * $bytes[0] / 1048576) / max(0.001, $totalSec), 3),
            'downloads_done' => array_values($done), 'control_probes' => $probes,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private function baselineLarge(int $sizeMb): void
    {
        $content = $this->makeContent($sizeMb);
        $name = 'bench-large-' . bin2hex(random_bytes(3)) . '.txt';
        $up = $this->uploadFileVia(0, $name, $content);
        echo json_encode([
            'mode' => 'baseline-large', 'size_mb' => $sizeMb, 'upload' => $up,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    // ==================== 第五轮新算法验证 ====================

    /**
     * 直接经 S3 预签名分片 URL 并发上传多文件/大文件（客户端直传，数据面绕过 PHP）。
     * @return array<string,mixed>
     */
    private function runDirectUpload(int $files, int $sizeMb, bool $reverseParts = false, bool $verify = false, bool $evil = false): array
    {
        $size = $sizeMb * 1048576;
        $content = $this->makeContent($sizeMb);
        if ($evil) {
            $content = '<?php echo 1;' . substr($content, 13);
        }
        $md5 = md5($content);
        $tokenHeaders = [
            'x-file-token-s: ' . $this->uploadToken,
            'x-file-token-e: AC2026',
            'Cookie: ' . $this->cookie,
            'Expect:',
        ];
        $names = [];
        for ($i = 1; $i <= $files; $i++) {
            $names[$i] = 'bench-direct-' . $i . '-' . bin2hex(random_bytes(3)) . ($evil ? '.jpg' : '.txt');
        }
        // 1) 并发 init（控制面）
        $mh = curl_multi_init();
        $pending = [];
        $initStart = microtime(true);
        foreach ($names as $i => $name) {
            $payload = json_encode(['name' => $name, 'size' => $size, 'type' => 'text/plain', 'pwd' => 'null', 'dic' => '/']);
            $ch = curl_init($this->baseUrl($i - 1) . '/upload/init');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => array_merge($tokenHeaders, ['Content-Type: application/json']),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 0,
            ]);
            curl_multi_add_handle($mh, $ch);
            $pending[(int)$ch] = ['ch' => $ch, 'i' => $i, 'name' => $name, 'start' => microtime(true)];
        }
        $initResults = [];
        $initTimes = [];
        $workerMs = 0.0;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.05);
            }
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                $id = (int)$ch;
                $meta = $pending[$id] ?? null;
                if ($meta === null) {
                    continue;
                }
                unset($pending[$id]);
                $body = (string)curl_multi_getcontent($ch);
                $ms = round((microtime(true) - $meta['start']) * 1000, 1);
                $json = json_decode($body, true);
                $initResults[$meta['i']] = is_array($json) ? $json : ['raw' => substr($body, 0, 300)];
                $initTimes[$meta['i']] = $ms;
                $workerMs += $ms;
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
        } while ($running);
        curl_multi_close($mh);
        $initSec = microtime(true) - $initStart;
        foreach ($initResults as $i => $res) {
            if (empty($res['success'])) {
                return [
                    'ok' => false, 'stage' => 'init', 'error' => $res,
                    'init' => ['total_sec' => round($initSec, 3), 'per_file_ms' => $initTimes],
                ];
            }
        }
        // 2) 所有文件的所有分片并发直传 S3，并在期间探测应用控制面
        $mh = curl_multi_init();
        $putPending = [];
        $putTimes = [];
        $partSeq = [];
        foreach ($initResults as $i => $res) {
            $parts = $res['parts'] ?? [];
            if ($reverseParts) {
                $parts = array_reverse($parts);
            }
            foreach ($parts as $part) {
                $partSeq[] = ['i' => $i, 'part' => $part];
            }
        }
        $directStart = microtime(true);
        foreach ($partSeq as $seq) {
            $part = $seq['part'];
            $bodyPart = substr($content, (int)$part['start'], (int)$part['size']);
            $ch = curl_init((string)$part['url']);
            $opts = [
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_POSTFIELDS => $bodyPart,
                CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Expect:'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 0,
            ];
            $ca = $this->root . '/private/certs/cacert.pem';
            if (is_file($ca)) {
                $opts[CURLOPT_CAINFO] = $ca;
            }
            curl_setopt_array($ch, $opts);
            curl_multi_add_handle($mh, $ch);
            $putPending[(int)$ch] = [
                'ch' => $ch, 'i' => $seq['i'], 'part' => $part, 'start' => microtime(true),
            ];
        }
        // 直传进行约 0.8s 后探测每个应用 worker 的控制面
        $pre = microtime(true);
        while (microtime(true) - $pre < 0.8) {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
        }
        $probeHandles = [];
        foreach ($this->ports as $port) {
            $pch = curl_init('http://127.0.0.1:' . $port . '/api-docs.php');
            curl_setopt_array($pch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 0]);
            curl_multi_add_handle($mh, $pch);
            $probeHandles[(int)$pch] = ['ch' => $pch, 'port' => $port, 'start' => microtime(true)];
        }
        $putResults = [];
        $probes = [];
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.1);
            }
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                $id = (int)$ch;
                if (isset($putPending[$id])) {
                    $meta = $putPending[$id];
                    unset($putPending[$id]);
                    $putResults[] = [
                        'file' => $meta['i'], 'part' => (int)$meta['part']['part_number'],
                        'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                        'ms' => round((microtime(true) - $meta['start']) * 1000, 1),
                    ];
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                } elseif (isset($probeHandles[$id])) {
                    $meta = $probeHandles[$id];
                    unset($probeHandles[$id]);
                    $probes[] = [
                        'port' => $meta['port'], 'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                        'ms' => round((microtime(true) - $meta['start']) * 1000, 1),
                        'parts_in_flight' => count($putPending),
                    ];
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                }
            }
        } while ($running);
        curl_multi_close($mh);
        $directSec = microtime(true) - $directStart;
        // 3) 并发 complete（控制面）
        $mh = curl_multi_init();
        $pending = [];
        $completeStart = microtime(true);
        foreach ($names as $i => $name) {
            $payload = json_encode(['upload_id' => $initResults[$i]['upload_id'] ?? '']);
            $ch = curl_init($this->baseUrl($i - 1) . '/upload/complete');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => array_merge($tokenHeaders, ['Content-Type: application/json']),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 0,
            ]);
            curl_multi_add_handle($mh, $ch);
            $pending[(int)$ch] = ['ch' => $ch, 'i' => $i, 'name' => $name, 'start' => microtime(true)];
        }
        $completeResults = [];
        $completeTimes = [];
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.05);
            }
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                $id = (int)$ch;
                $meta = $pending[$id] ?? null;
                if ($meta === null) {
                    continue;
                }
                unset($pending[$id]);
                $body = (string)curl_multi_getcontent($ch);
                $ms = round((microtime(true) - $meta['start']) * 1000, 1);
                $json = json_decode($body, true);
                $completeResults[$meta['i']] = is_array($json) ? $json : ['raw' => substr($body, 0, 300)];
                $completeTimes[$meta['i']] = $ms;
                $workerMs += $ms;
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
        } while ($running);
        curl_multi_close($mh);
        $completeSec = microtime(true) - $completeStart;

        $stored = [];
        $verifyResults = [];
        $filesOut = [];
        foreach ($names as $i => $name) {
            $row = $this->findFile($name);
            if ($row !== null) {
                $this->createdFiles[] = (string)$row['id'];
            }
            $storedSize = $row !== null ? StorageManager::sizeOfRecord((string)$row['asets']) : null;
            $stored[$i] = [
                'db_created' => $row !== null,
                'db_size_mb' => $row['sizes'] ?? null,
                'storage_size_bytes' => $storedSize,
            ];
            $encId = $row !== null ? \App\Support\Crypto::encodeId((string)$row['id']) : null;
            $filesOut[$i] = ['name' => $name, 'enc_id' => $encId, 'file_id' => $row['id'] ?? null];
            if ($verify && $row !== null) {
                $target = StorageManager::forRecord((string)$row['asets']);
                $url = $target['storage']->presignedRangeUrl((string)$target['key'], 0, $size - 1, 300);
                $hash = hash_init('md5');
                $got = 0;
                $ch = curl_init($url);
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => ['Range: bytes=0-' . ($size - 1)],
                    CURLOPT_TIMEOUT => 0,
                    CURLOPT_WRITEFUNCTION => static function ($ch, $data) use (&$got, $hash): int {
                        $len = strlen($data);
                        $got += $len;
                        hash_update($hash, $data);
                        return $len;
                    },
                ];
                $ca = $this->root . '/private/certs/cacert.pem';
                if (is_file($ca)) {
                    $opts[CURLOPT_CAINFO] = $ca;
                }
                curl_setopt_array($ch, $opts);
                $t = microtime(true);
                curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
                $verifyResults[$i] = [
                    'ok' => $code === 206 && $got === $size && hash_final($hash) === $md5,
                    'http' => $code, 'bytes' => $got, 'sec' => round(microtime(true) - $t, 3),
                ];
            }
        }
        return [
            'ok' => empty($putResults) ? false : true,
            'files' => $files, 'size_mb' => $sizeMb, 'md5' => $md5,
            'init' => [
                'ok' => true, 'total_sec' => round($initSec, 3), 'per_file_ms' => $initTimes,
                'worker_ms_total' => array_sum($initTimes),
            ],
            'direct_put' => [
                'total_sec' => round($directSec, 3),
                'aggregate_mb_s' => round(($files * $sizeMb) / max(0.001, $directSec), 3),
                'parts' => $putResults,
                'ok' => !in_array(false, array_map(static fn ($p) => $p['code'] >= 200 && $p['code'] < 300, $putResults), true),
                'probes' => $probes,
            ],
            'complete' => [
                'total_sec' => round($completeSec, 3), 'per_file_ms' => $completeTimes,
                'worker_ms_total' => array_sum($completeTimes),
                'results' => $completeResults,
            ],
            'worker_ms_total' => round($workerMs, 1),
            'stored' => $stored,
            'files_out' => $filesOut,
            'verify' => $verifyResults,
        ];
    }

    private function directUpload(int $files, int $sizeMb, bool $verify, bool $reverse, bool $evil = false): void
    {
        $res = $this->runDirectUpload($files, $sizeMb, $reverse, $verify, $evil);
        $res['mode'] = 'direct-upload';
        $res['reverse_parts'] = $reverse;
        $res['evil_content'] = $evil;
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * 租约下载客户端 + 并发压测：客户端只经 PHP 取短时租约，数据直连 S3（Range 绑定 URL）。
     */
    private function leaseDownload(int $downloads, int $sizeMb, bool $nonVip): void
    {
        if ($nonVip) {
            Database::pdo()->prepare('UPDATE `user` SET `vip` = ? WHERE `id` = ?')
                ->execute(['1970-01-01 00:00:00', 'AC2026']);
        }
        // 先在当前（可能非 VIP）身份下直传一个测试文件用于下载
        $up = $this->runDirectUpload(1, $sizeMb, false, false);
        if (empty($up['ok']) || empty($up['files_out'][1]['enc_id'])) {
            echo json_encode(['mode' => 'lease-download', 'error' => 'prepare file failed', 'upload' => $up], JSON_UNESCAPED_UNICODE) . "\n";
            return;
        }
        $encId = (string)$up['files_out'][1]['enc_id'];
        $expectedMd5 = (string)$up['md5'];
        $size = $sizeMb * 1048576;
        $mh = curl_multi_init();
        $states = [];
        $handles = [];
        $ca = $this->root . '/private/certs/cacert.pem';
        for ($d = 0; $d < $downloads; $d++) {
            $states[$d] = [
                'done' => false, 'error' => null, 'started' => microtime(true),
                'ticket' => null, 'offset' => 0, 'active' => null, 'controlRequests' => 0,
                'controlMs' => 0.0, 'dataRequests' => 0, 'dataBytes' => 0, 'waitMsTotal' => 0,
                'waitUntil' => 0.0, 'hash' => hash_init('md5'), 'leaseStartBytes' => 0,
            ];
        }
        $addControl = function (int $d) use (&$states, &$handles, $mh, $encId): void {
            $st = &$states[$d];
            $portIdx = $d + $st['controlRequests'];
            $params = ['offset' => (string)$st['offset']];
            if ($st['ticket'] === null) {
                $params['id'] = $encId;
            } else {
                $params['ticket'] = $st['ticket'];
            }
            $url = $this->baseUrl($portIdx) . '/files/lease.php?' . http_build_query($params);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie, 'Expect:'],
                CURLOPT_TIMEOUT => 0,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[(int)$ch] = ['type' => 'control', 'd' => $d, 'ch' => $ch, 'start' => microtime(true)];
            $st['active'] = 'control';
        };
        for ($d = 0; $d < $downloads; $d++) {
            $addControl($d);
        }
        $probes = [];
        $probeHandles = [];
        $probeScheduledAt = microtime(true) + 0.5;
        $probesDone = false;
        $probesAtBytes = 0;
        $probesActive = 0;
        // 事件循环
        $lastProbeAdd = 0.0;
        while (true) {
            $allDone = true;
            $now = microtime(true);
            foreach ($states as $d => &$st) {
                if (!$st['done']) {
                    $allDone = false;
                    if ($st['active'] === null && $st['waitUntil'] <= $now) {
                        $addControl($d);
                    }
                }
            }
            unset($st);
            if (!$probesDone && $now >= $probeScheduledAt && !$allDone) {
                $probesAtBytes = array_sum(array_column($states, 'dataBytes'));
                $probesActive = count(array_filter($states, static fn ($s) => !$s['done']));
                foreach ($this->ports as $port) {
                    $pch = curl_init('http://127.0.0.1:' . $port . '/api-docs.php');
                    curl_setopt_array($pch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 0]);
                    curl_multi_add_handle($mh, $pch);
                    $handles[(int)$pch] = ['type' => 'probe', 'port' => $port, 'ch' => $pch, 'start' => microtime(true)];
                }
                $probesDone = true;
            }
            if ($allDone && !$handles) {
                break;
            }
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.05);
            } else {
                usleep(20000);
            }
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                $id = (int)$ch;
                $meta = $handles[$id] ?? null;
                if ($meta === null) {
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                    continue;
                }
                unset($handles[$id]);
                $type = $meta['type'];
                if ($type === 'probe') {
                    $probes[] = [
                        'port' => $meta['port'],
                        'code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                        'ms' => round((microtime(true) - $meta['start']) * 1000, 1),
                        'active_downloads' => $probesActive,
                        'bytes_done_at_probe_add' => $probesAtBytes,
                    ];
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                    continue;
                }
                $d = (int)$meta['d'];
                $st = &$states[$d];
                if ($type === 'control') {
                    $body = (string)curl_multi_getcontent($ch);
                    $ms = (microtime(true) - $meta['start']) * 1000;
                    $st['controlRequests']++;
                    $st['controlMs'] += $ms;
                    $st['active'] = null;
                    $json = json_decode($body, true);
                    if (!is_array($json)) {
                        $st['error'] = 'bad json: ' . substr($body, 0, 120);
                        $st['done'] = true;
                        curl_multi_remove_handle($mh, $ch);
                        curl_close($ch);
                        unset($st);
                        continue;
                    }
                    if (empty($json['success'])) {
                        $st['error'] = 'control error: ' . (string)($json['message'] ?? 'unknown') . ' http=' . (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                        $st['done'] = true;
                        curl_multi_remove_handle($mh, $ch);
                        curl_close($ch);
                        unset($st);
                        continue;
                    }
                    if (($json['mode'] ?? '') !== 'range-lease') {
                        $st['error'] = 'unexpected mode: ' . (string)($json['mode'] ?? '');
                        $st['done'] = true;
                        curl_multi_remove_handle($mh, $ch);
                        curl_close($ch);
                        unset($st);
                        continue;
                    }
                    if (!empty($json['ticket'])) {
                        $st['ticket'] = (string)$json['ticket'];
                    }
                    $leases = $json['leases'] ?? [];
                    if (empty($leases)) {
                        if (!empty($json['eof'])) {
                            $st['done'] = true;
                        } else {
                            $wait = max(10, (int)($json['wait_ms'] ?? 100));
                            $st['waitMsTotal'] += $wait;
                            $st['waitUntil'] = microtime(true) + $wait / 1000;
                        }
                        curl_multi_remove_handle($mh, $ch);
                        curl_close($ch);
                        unset($st);
                        continue;
                    }
                    $lease = $leases[0];
                    $st['dataRequests']++;
                    $st['leaseStartBytes'] = $st['dataBytes'];
                    $dch = curl_init((string)$lease['url']);
                    $opts = [
                        CURLOPT_RETURNTRANSFER => false,
                        CURLOPT_TIMEOUT => 0,
                        CURLOPT_HTTPHEADER => ['Range: ' . (string)$lease['range'], 'Expect:'],
                        CURLOPT_WRITEFUNCTION => static function ($ch, $data) use (&$states, $d): int {
                            $len = strlen($data);
                            $states[$d]['dataBytes'] += $len;
                            hash_update($states[$d]['hash'], $data);
                            return $len;
                        },
                    ];
                    if (is_file($ca)) {
                        $opts[CURLOPT_CAINFO] = $ca;
                    }
                    curl_setopt_array($dch, $opts);
                    curl_multi_add_handle($mh, $dch);
                    $handles[(int)$dch] = [
                        'type' => 'data', 'd' => $d, 'ch' => $dch, 'lease' => $lease, 'start' => microtime(true),
                    ];
                    $st['active'] = 'data';
                } elseif ($type === 'data') {
                    $lease = $meta['lease'];
                    $st['active'] = null;
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $delta = $st['dataBytes'] - $st['leaseStartBytes'];
                    $expected = (int)$lease['bytes'];
                    if (($code !== 206 && $code !== 200) || $delta !== $expected) {
                        $st['error'] = "data error http={$code} bytes={$delta} expected={$expected}";
                        $st['done'] = true;
                    } else {
                        $st['offset'] = (int)$lease['end'] + 1;
                        if ($st['offset'] >= $size) {
                            $st['done'] = true;
                        } else {
                            $st['waitUntil'] = 0.0;
                        }
                    }
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                }
                unset($st);
            }
        }
        curl_multi_close($mh);
        $totalSec = microtime(true) - min(array_map(static fn ($s) => $s['started'], $states));
        $perDownload = [];
        $allOk = true;
        $workerMs = 0.0;
        $controlReq = 0;
        $controlMax = 0.0;
        $waitTotal = 0;
        $dataReq = 0;
        foreach ($states as $d => $st) {
            $md5 = hash_final($st['hash']);
            $ok = $st['error'] === null && $st['dataBytes'] === $size && $md5 === $expectedMd5;
            $allOk = $allOk && $ok;
            $workerMs += $st['controlMs'];
            $controlReq += $st['controlRequests'];
            $controlMax = max($controlMax, $st['controlRequests'] > 0 ? $st['controlMs'] / $st['controlRequests'] : 0);
            $waitTotal += $st['waitMsTotal'];
            $dataReq += $st['dataRequests'];
            $perDownload[] = [
                'i' => $d, 'ok' => $ok, 'error' => $st['error'],
                'elapsed_ms' => round((microtime(true) - $st['started']) * 1000, 1),
                'bytes' => $st['dataBytes'], 'md5_match' => $md5 === $expectedMd5,
                'control_requests' => $st['controlRequests'],
                'control_ms_total' => round($st['controlMs'], 1),
                'data_requests' => $st['dataRequests'],
                'wait_ms_total' => $st['waitMsTotal'],
            ];
        }
        echo json_encode([
            'mode' => 'lease-download', 'workers' => count($this->ports), 'downloads' => $downloads,
            'size_mb' => $sizeMb, 'nonvip' => $nonVip,
            'file_out' => $up['files_out'][1] ?? null,
            'total_sec' => round($totalSec, 3),
            'aggregate_mb_s' => round(($downloads * $sizeMb) / max(0.001, $totalSec), 3),
            'all_ok' => $allOk,
            'worker_ms_total' => round($workerMs, 1),
            'control' => [
                'requests' => $controlReq,
                'total_ms' => round($workerMs, 1),
                'avg_ms' => $controlReq > 0 ? round($workerMs / $controlReq, 1) : 0,
                'max_avg_per_download_ms' => round($controlMax, 1),
            ],
            'data_requests' => $dataReq,
            'wait_ms_total' => $waitTotal,
            'control_probes' => $probes,
            'per_download' => $perDownload,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }
}

try {
    (new AppBench())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
}

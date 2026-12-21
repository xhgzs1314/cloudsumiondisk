<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Jobs\GenerateThumbnailJob;
use App\Jobs\JobInterface;
use App\Jobs\Queue;
use App\Jobs\Worker;
use App\Repositories\FileRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\FileService;
use App\Services\QuotaService;
use App\Services\ThumbnailService;
use App\Services\UploadService;
use App\Storage\StorageManager;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Password;
use App\Support\RedisClient;
use PHPUnit\Framework\TestCase;

final class OkJob implements JobInterface
{
    public function handle(array $payload): array
    {
        return ['x' => $payload['x'] ?? null, 'ok' => true];
    }
}

final class FlakyJob implements JobInterface
{
    public function handle(array $payload): array
    {
        throw new \RuntimeException('boom');
    }
}

final class UploadQueueIntegrationTest extends TestCase
{
    private \PDO $pdo;
    /** @var array<int,string> */
    private array $userIds = [];
    /** @var array<int,string> */
    private array $fileIds = [];

    protected function setUp(): void
    {
        $this->pdo = Database::pdo();
    }

    protected function tearDown(): void
    {
        foreach ($this->fileIds as $id) {
            $stmt = $this->pdo->prepare('DELETE FROM `files` WHERE `id` = ?');
            $stmt->execute([$id]);
            @unlink(CSD_STORAGE_PATH . '/thumbnails/' . $id . '.jpg');
        }
        foreach ($this->userIds as $uid) {
            $stmt = $this->pdo->prepare('DELETE FROM `files` WHERE `froms` = ?');
            $stmt->execute([$uid]);
            $stmt = $this->pdo->prepare('DELETE FROM `user` WHERE `id` = ?');
            $stmt->execute([$uid]);
            try {
                RedisClient::connection()->del('csd:quota:reserved:' . $uid);
            } catch (\Throwable $e) {
            }
            $dir = CSD_STORAGE_PATH . '/uploads/' . $uid;
            if (is_dir($dir)) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($it as $file) {
                    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
                }
                @rmdir($dir);
            }
        }
    }

    private function makeUser(float $capacity): string
    {
        $uid = 'TU' . strtoupper(bin2hex(random_bytes(4)));
        $this->userIds[] = $uid;
        (new UserRepository())->create([
            'id' => $uid, 'username' => strtolower($uid), 'password' => Password::hash('secret123'),
            'bdmail' => $uid . '@example.com', 'capacity' => $capacity, 'rate' => 5,
            'rated' => 0, 'capacityed' => 0, 'vip' => '1970-01-01 00:00:00', 'qddate' => '1970-01-01 00:00:00',
        ]);
        return $uid;
    }

    /** @return array{0:string,1:array<string,string>} */
    private function auth(string $uid): array
    {
        $tokenPlain = AuthService::issueToken($uid);
        $cipher = Crypto::encrypt($tokenPlain, 'E', (string)Config::get('app_key', ''));
        return [$cipher, []];
    }

    /** @param array<string,mixed> $overrides */
    private function upload(string $uid, string $cipher, string $fileName, string $body, array $overrides = []): array
    {
        $headers = array_merge([
            'x-file-token-s' => $cipher,
            'x-file-token-e' => $uid,
            'x-file-password' => 'null',
            'x-file-chunkindex' => '1',
            'x-file-totalchunks' => '1',
            'x-file-uploadid' => 'up-' . bin2hex(random_bytes(6)),
            'x-file-dicid' => '/',
            'x-file-name' => rawurlencode($fileName),
            'x-file-type' => 'text/plain',
            'x-file-sizeall' => (string)strlen($body),
        ], $overrides);
        $server = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_CONTENT_RANGE' => 'bytes 0-' . (strlen($body) - 1) . '/' . strlen($body),
            'REMOTE_ADDR' => '127.0.0.1',
        ];
        return UploadService::handle($server, $headers, $body);
    }

    private function findFile(string $uid, string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `files` WHERE `froms` = ? AND `names` = ? ORDER BY `timei` DESC LIMIT 1');
        $stmt->execute([$uid, $name]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function testUploadSuccessStoresFileAndChargesQuota(): void
    {
        $uid = $this->makeUser(2.0);
        [$cipher] = $this->auth($uid);
        $name = 'p2-upload-' . bin2hex(random_bytes(4)) . '.txt';
        $body = 'hello p2 upload';
        $res = $this->upload($uid, $cipher, $name, $body);
        $this->assertTrue($res['success'], json_encode($res, JSON_UNESCAPED_UNICODE));
        $row = $this->findFile($uid, $name);
        $this->assertNotNull($row);
        $this->fileIds[] = $row['id'];
        $this->assertStringStartsWith($uid . '/', $row['asets']);
        $this->assertTrue(StorageManager::local()->exists($row['asets']));
        $this->assertSame($body, StorageManager::local()->size($row['asets']) === strlen($body) ? $body : '');
        $this->assertGreaterThan(0, (float)(new UserRepository())->findById($uid)['capacityed']);
        $this->assertSame(0, QuotaService::reservedBytes($uid));

        // P3 F-07：删除进入回收站（保留存储），彻底删除后再移除存储与数据行
        $del = FileService::deleteFile($uid, Crypto::encodeId($row['id']));
        $this->assertTrue($del['success']);
        $this->assertTrue(StorageManager::local()->exists($row['asets']));
        $deletedRow = $this->findFile($uid, $name);
        $this->assertNotNull($deletedRow);
        $this->assertNotEmpty($deletedRow['deleted_at']);
        $purged = \App\Services\RecycleBinService::purge($uid, [Crypto::encodeId($row['id'])], []);
        $this->assertTrue($purged['success'], json_encode($purged, JSON_UNESCAPED_UNICODE));
        $this->assertFalse(StorageManager::local()->exists($row['asets']));
        $this->assertNull($this->findFile($uid, $name));
    }

    public function testUploadRejectsExecutableExtensionsAndPhpContent(): void
    {
        $uid = $this->makeUser(2.0);
        [$cipher] = $this->auth($uid);
        $res1 = $this->upload($uid, $cipher, 'shell.php', 'hello');
        $this->assertFalse($res1['success']);
        $this->assertSame('file type not allowed', $res1['message']);
        $res2 = $this->upload($uid, $cipher, 'double.php.jpg', 'hello');
        $this->assertFalse($res2['success']);
        $this->assertSame('file type not allowed', $res2['message']);

        $evilName = 'evil-' . bin2hex(random_bytes(4)) . '.jpg';
        $res3 = $this->upload($uid, $cipher, $evilName, '<?php echo 1;');
        $this->assertFalse($res3['success']);
        $this->assertSame('error: failed to upload file', $res3['message']);
        $this->assertNull($this->findFile($uid, $evilName));
        $this->assertSame(0, QuotaService::reservedBytes($uid));
    }

    public function testUploadRejectsQuotaOverflowAndIdentityMismatch(): void
    {
        $uid = $this->makeUser(0.0000001); // ~107 bytes
        [$cipher] = $this->auth($uid);
        $body = str_repeat('a', 400);
        $res = $this->upload($uid, $cipher, 'too-big.txt', $body);
        $this->assertFalse($res['success']);
        $this->assertSame('error: not enough space', $res['message']);
        $this->assertNull($this->findFile($uid, 'too-big.txt'));
        $this->assertSame(0, QuotaService::reservedBytes($uid));

        $other = $this->makeUser(2.0);
        $bad = $this->upload($other, $cipher, 'mismatch.txt', 'hello', ['x-file-token-e' => $other]);
        $this->assertFalse($bad['success']);
        $this->assertSame('identity mismatch', $bad['message']);
    }

    public function testThumbnailServiceAndJob(): void
    {
        $uid = $this->makeUser(2.0);
        $fid = 'TH' . strtoupper(bin2hex(random_bytes(4)));
        $this->fileIds[] = $fid;
        $key = $uid . '/' . $fid . '_pic.png';
        $img = imagecreatetruecolor(400, 200);
        $color = imagecolorallocate($img, 33, 71, 95);
        imagefill($img, 0, 0, $color);
        ob_start();
        imagepng($img);
        $png = (string)ob_get_clean();
        imagedestroy($img);
        StorageManager::local()->putRange($key, 0, $png);
        (new FileRepository())->insert([
            'id' => $fid, 'names' => 'pic.png', 'pwd' => 'null', 'froms' => $uid,
            'timei' => date('Y-m-d H:i:s'), 'asets' => $key, 'numd' => -1, 'isdic' => '/', 'sizes' => 0.01,
        ]);
        $result = ThumbnailService::generate($fid);
        $this->assertSame($fid, $result['fileid']);
        $this->assertSame(240, $result['width']);
        $this->assertSame(120, $result['height']);
        $this->assertFileExists(CSD_STORAGE_PATH . '/' . $result['thumb']);

        $prefix = 'csd:q:test:' . bin2hex(random_bytes(4)) . ':';
        $queue = new Queue($prefix);
        $worker = new Worker($queue, [GenerateThumbnailJob::class => GenerateThumbnailJob::class]);
        try {
            $jobId = $queue->push(GenerateThumbnailJob::class, ['file_id' => $fid]);
            $run = $worker->runOnce();
            $this->assertSame('done', $run['status']);
            $this->assertSame($fid, $queue->status($jobId)['result']['fileid']);
        } finally {
            $queue->purge();
        }
    }

    public function testQueueRetriesThenDeadLettersAndReportsStatus(): void
    {
        $prefix = 'csd:q:test:' . bin2hex(random_bytes(4)) . ':';
        $queue = new Queue($prefix);
        $worker = new Worker($queue, [
            OkJob::class => OkJob::class,
            FlakyJob::class => FlakyJob::class,
        ]);
        try {
            $okId = $queue->push(OkJob::class, ['x' => 42]);
            $r1 = $worker->runOnce();
            $this->assertSame('done', $r1['status']);
            $this->assertSame('done', $queue->status($okId)['status']);
            $this->assertSame(['x' => 42, 'ok' => true], $queue->status($okId)['result']);

            $failId = $queue->push(FlakyJob::class, [], 0, 2);
            $r2 = $worker->runOnce();
            $this->assertSame('retrying', $r2['status']);
            $job = $queue->status($failId);
            $this->assertSame(1, (int)$job['attempts']);
            $this->assertSame('queued', $job['status']);
            // 将退避时间拨到过去，立即验证第二次失败进入死信
            RedisClient::connection()->zAdd($prefix . 'delayed', time() - 5, $failId);
            $r3 = $worker->runOnce();
            $this->assertSame('failed', $r3['status']);
            $this->assertSame('failed', $queue->status($failId)['status']);
            $this->assertSame('boom', $queue->status($failId)['error']);
            $stats = $queue->stats();
            $this->assertSame(1, (int)$stats['dead']);
            $this->assertSame('1', (string)($stats['counters']['completed'] ?? '0'));
            $this->assertSame('1', (string)($stats['counters']['retried'] ?? '0'));
            $this->assertSame('1', (string)($stats['counters']['failed'] ?? '0'));
        } finally {
            $queue->purge();
        }
    }
}

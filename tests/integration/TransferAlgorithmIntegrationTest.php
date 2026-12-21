<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Jobs\CleanupUploadsJob;
use App\Services\DownloadLeaseService;
use App\Services\UploadSessionStore;
use App\Support\RedisClient;
use PHPUnit\Framework\TestCase;

/**
 * 第五轮：双平面传输核心算法测试（Redis Lua 状态机 / 令牌桶 / 租约票据）。
 * 使用开发 Redis，不依赖真实 S3 网络；真实 S3 链路见 tests/tools/s3-bench.php 与 app-bench.php。
 */
final class TransferAlgorithmIntegrationTest extends TestCase
{
    /** @var array<int,string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        RedisClient::connection()->ping();
    }

    protected function tearDown(): void
    {
        try {
            $redis = RedisClient::connection();
            foreach ($this->redisKeys as $key) {
                $redis->del($key);
            }
        } catch (\Throwable $e) {
        }
    }

    private function trackKey(string $key): string
    {
        $this->redisKeys[] = $key;
        return $key;
    }

    private function makeSession(string $uploadKey, int $total, string $mode = 'proxy'): array
    {
        return [
            'upload_key' => $uploadKey,
            'uid' => 'TU' . bin2hex(random_bytes(2)),
            'fileid' => 'F' . bin2hex(random_bytes(3)),
            'name' => 'unit-' . bin2hex(random_bytes(2)) . '.txt',
            'type' => 'text/plain',
            'pwd' => 'null',
            'dic' => '/',
            'total' => $total,
            'driver' => 's3',
            'storage_key' => 'unit/key.bin',
            'temp_key' => '_tmp/unit/key.bin',
            'multipart_id' => 'mp-' . bin2hex(random_bytes(3)),
            'mode' => $mode,
            'part_size' => 5 * 1024 * 1024,
            'state' => 'active',
            'parts' => [],
            'created_at' => time(),
        ];
    }

    public function testRegisterPartOutOfOrderIsAtomicAndClaimsOnce(): void
    {
        $redis = RedisClient::connection();
        $uploadKey = 'unit-' . bin2hex(random_bytes(4));
        $this->trackKey(UploadSessionStore::key($uploadKey));
        $this->assertTrue(UploadSessionStore::put($redis, $this->makeSession($uploadKey, 15)));

        // 乱序 3 -> 1 -> 2：按覆盖字节数合并，只有最后补齐字节的请求 claim
        $r3 = UploadSessionStore::registerPart($redis, $uploadKey, 3, 10, 14, '"e3"', 5);
        $this->assertSame('ok', $r3['status']);
        $r1 = UploadSessionStore::registerPart($redis, $uploadKey, 1, 0, 4, '"e1"', 5);
        $this->assertSame('ok', $r1['status']);
        $r2 = UploadSessionStore::registerPart($redis, $uploadKey, 2, 5, 9, '"e2"', 5);
        $this->assertSame('claimed', $r2['status']);
        $this->assertSame('completing', $r2['session']['state'] ?? null);

        // 幂等重复登记相同分片不触发第二次 complete
        $dup = UploadSessionStore::registerPart($redis, $uploadKey, 2, 5, 9, '"e2"', 5);
        $this->assertSame('duplicate', $dup['status']);
        $inProgress = UploadSessionStore::registerPart($redis, $uploadKey, 4, 15, 15, '"x"', 1);
        $this->assertContains($inProgress['status'], ['overlap', 'invalid']);

        // 冲突/重叠分片拒绝
        $conflict = UploadSessionStore::registerPart($redis, $uploadKey, 1, 0, 4, '"other"', 5);
        $this->assertSame('conflict', $conflict['status']);
        $overlap = UploadSessionStore::registerPart($redis, $uploadKey, 5, 3, 7, '"e5"', 5);
        $this->assertSame('overlap', $overlap['status']);
        $parts = UploadSessionStore::partsForComplete($r2['session']);
        $this->assertSame(['"e1"', '"e2"', '"e3"'], array_column($parts, 'ETag'));
        $this->assertSame([1, 2, 3], array_column($parts, 'PartNumber'));
    }

    public function testConcurrentClaimsHaveSingleWinner(): void
    {
        $redis = RedisClient::connection();
        $uploadKey = 'unit-' . bin2hex(random_bytes(4));
        $this->trackKey(UploadSessionStore::key($uploadKey));
        UploadSessionStore::put($redis, $this->makeSession($uploadKey, 10));
        // 分两片分别登记，第二片补齐；再模拟另一请求对同片重复登记
        $a = UploadSessionStore::registerPart($redis, $uploadKey, 1, 0, 4, '"a"', 5);
        $this->assertSame('ok', $a['status']);
        $b = UploadSessionStore::registerPart($redis, $uploadKey, 2, 5, 9, '"b"', 5);
        $this->assertSame('claimed', $b['status']);
        $c = UploadSessionStore::registerPart($redis, $uploadKey, 2, 5, 9, '"b"', 5);
        $this->assertSame('duplicate', $c['status']);
        // 若状态已 completing 后又有新分片（覆盖会超出 total），必须 invalid/overlap，不会二次 claim
        $d = UploadSessionStore::registerPart($redis, $uploadKey, 3, 10, 10, '"c"', 1);
        $this->assertSame('invalid', $d['status']);
    }

    public function testDirectClaimResetAndIdentityGuard(): void
    {
        $redis = RedisClient::connection();
        $uploadKey = 'direct-' . bin2hex(random_bytes(4));
        $this->trackKey(UploadSessionStore::key($uploadKey));
        $session = $this->makeSession($uploadKey, 12, 'direct');
        $uid = (string)$session['uid'];
        UploadSessionStore::put($redis, $session);

        $bad = UploadSessionStore::claimDirect($redis, $uploadKey, 'OTHER');
        $this->assertSame('identity', $bad['status']);
        $first = UploadSessionStore::claimDirect($redis, $uploadKey, $uid);
        $this->assertSame('claimed', $first['status']);
        $this->assertSame('completing', $first['session']['state'] ?? null);
        $second = UploadSessionStore::claimDirect($redis, $uploadKey, $uid);
        $this->assertSame('in_progress', $second['status']);

        $this->assertTrue(UploadSessionStore::resetCompleting($redis, $uploadKey));
        $third = UploadSessionStore::claimDirect($redis, $uploadKey, $uid);
        $this->assertSame('claimed', $third['status']);
        $this->assertFalse(UploadSessionStore::claimDirect($redis, 'missing-key', $uid)['status'] === 'claimed');
    }

    public function testTokenBucketRateBurstAndWait(): void
    {
        $key = $this->trackKey('csd:dl:lease:unit-' . bin2hex(random_bytes(4)));
        $t0 = 1_700_000_000_000;
        $rate = 256000;
        $burst = 524288;
        $desired = 524288;
        $minGrant = 128000;
        $first = DownloadLeaseService::consumeTokens($key, $rate, $burst, $desired, $minGrant, $t0, 60);
        $this->assertSame($burst, $first['grant']);
        $this->assertSame(0, $first['wait_ms']);

        $second = DownloadLeaseService::consumeTokens($key, $rate, $burst, $desired, $minGrant, $t0, 60);
        $this->assertSame(0, $second['grant']);
        $this->assertGreaterThanOrEqual(1, $second['wait_ms']);
        // 500ms 后应攒够 minGrant（128000 = rate/2）
        $this->assertLessThanOrEqual(510, $second['wait_ms']);
        $after = DownloadLeaseService::consumeTokens($key, $rate, $burst, $desired, $minGrant, $t0 + $second['wait_ms'], 60);
        $this->assertGreaterThanOrEqual($minGrant - 1, $after['grant']);
        $this->assertLessThanOrEqual($burst, $after['grant']);
        // 更长时间后令牌不超过 burst（不囤积）
        $capped = DownloadLeaseService::consumeTokens($key, $rate, $burst, $desired, $minGrant, $t0 + 60_000, 60);
        $this->assertSame($burst, $capped['grant']);
    }

    public function testLeaseTicketSignatureAndExpiry(): void
    {
        $ticket = DownloadLeaseService::issueTicket([
            'v' => 1, 'jti' => 'abc123', 'file_id' => 'F1', 'uid' => 'U1',
            'name' => 'a.txt', 'size' => 1024, 'speed' => 256000, 'flag' => -1,
            'exp' => time() + 60,
        ]);
        $payload = DownloadLeaseService::verifyTicket($ticket);
        $this->assertIsArray($payload);
        $this->assertSame('F1', $payload['file_id']);
        $this->assertNull(DownloadLeaseService::verifyTicket($ticket . 'x'));
        // 篡改负载（改 file_id）但保留旧签名必须失败
        [$body, $sig] = explode('.', $ticket, 2);
        $decoded = json_decode((string)base64_decode(strtr($body, '-_', '+/'), true), true);
        $decoded['file_id'] = 'F2';
        $tamperedBody = rtrim(strtr(base64_encode((string)json_encode($decoded)), '+/', '-_'), '=');
        $this->assertNull(DownloadLeaseService::verifyTicket($tamperedBody . '.' . $sig));
        $expired = DownloadLeaseService::issueTicket([
            'v' => 1, 'jti' => 'abc124', 'file_id' => 'F1', 'uid' => 'U1',
            'name' => 'a.txt', 'size' => 1024, 'speed' => 256000, 'flag' => -1,
            'exp' => time() - 1,
        ]);
        $this->assertNull(DownloadLeaseService::verifyTicket($expired));
    }

    public function testLeaseHandleRejectsInvalidInputs(): void
    {
        $missing = DownloadLeaseService::handle([], null);
        $this->assertSame(400, $missing['status']);
        $this->assertFalse($missing['json']['success']);

        $badTicket = DownloadLeaseService::handle(['ticket' => 'bad.signature'], null);
        $this->assertSame(401, $badTicket['status']);
        $this->assertFalse($badTicket['json']['success']);

        $ticket = DownloadLeaseService::issueTicket([
            'v' => 1, 'jti' => 'unit-missing', 'file_id' => 'NO_SUCH_FILE',
            'uid' => '', 'name' => 'x.txt', 'size' => 10, 'speed' => 1024, 'flag' => -1,
            'exp' => time() + 60,
        ]);
        $notFound = DownloadLeaseService::handle(['ticket' => $ticket, 'offset' => '0'], null);
        $this->assertSame(404, $notFound['status']);
        $this->assertFalse($notFound['json']['success']);

        $expiredTicket = DownloadLeaseService::issueTicket([
            'v' => 1, 'jti' => 'unit-expired', 'file_id' => 'NO_SUCH_FILE',
            'uid' => '', 'name' => 'x.txt', 'size' => 10, 'speed' => 1024, 'flag' => -1,
            'exp' => time() - 5,
        ]);
        $expired = DownloadLeaseService::handle(['ticket' => $expiredTicket, 'offset' => '0'], null);
        $this->assertSame(401, $expired['status']);
    }

    public function testCleanupUploadsJobRemovesExpiredStaleSession(): void
    {
        $redis = RedisClient::connection();
        $uploadKey = 'stale-' . bin2hex(random_bytes(4));
        $this->trackKey(UploadSessionStore::key($uploadKey));
        $session = $this->makeSession($uploadKey, 12);
        $session['driver'] = 'local';
        $session['multipart_id'] = '';
        $session['created_at'] = time() - 3600;
        UploadSessionStore::put($redis, $session);
        $this->assertNotNull(UploadSessionStore::get($redis, $uploadKey));
        $result = (new CleanupUploadsJob())->handle(['ttl' => 60]);
        $this->assertGreaterThanOrEqual(1, (int)($result['sessions_cleaned'] ?? 0));
        $this->assertNull(UploadSessionStore::get($redis, $uploadKey));
    }
}

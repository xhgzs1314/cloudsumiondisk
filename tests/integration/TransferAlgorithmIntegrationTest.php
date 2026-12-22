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

    public function testTicketV3CarriesConstraintsAndKeyId(): void
    {
        $payload = [
            'jti' => 'constraint-' . bin2hex(random_bytes(3)), 'file_id' => 'F9', 'uid' => 'U9',
            'name' => 'a.txt', 'size' => 1024, 'speed' => 256000, 'flag' => -1,
            'lo' => 0, 'hi' => 0, 'granted' => 0, 'max_bytes' => 1024,
            'renew' => 0, 'max_renew' => 600,
            'bind' => ['ip' => 'aaaaaaaa', 'ua' => 'bbbbbbbb'],
            'exp' => time() + 300,
        ];
        $ticket = DownloadLeaseService::issueTicket($payload);
        $decoded = DownloadLeaseService::verifyTicket($ticket);
        $this->assertIsArray($decoded);
        $this->assertSame(3, (int)$decoded['v']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', (string)$decoded['kid']);
        $this->assertSame(0, (int)$decoded['hi']);
        $this->assertSame(1024, (int)$decoded['max_bytes']);
        $this->assertSame('aaaaaaaa', (string)$decoded['bind']['ip']);
    }

    public function testTicketSubjectBindingRejectsAnotherCaller(): void
    {
        $base = [
            'v' => 3, 'kid' => 'ignored', 'jti' => 'subject-' . bin2hex(random_bytes(3)),
            'file_id' => 'NO_SUCH_FILE', 'uid' => 'U1', 'name' => 'x.txt', 'size' => 10,
            'speed' => 1024, 'flag' => -1, 'hi' => 0, 'granted' => 0, 'max_bytes' => 10,
            'renew' => 0, 'max_renew' => 600, 'exp' => time() + 60,
        ];
        $ticket = DownloadLeaseService::issueTicket($base);
        $other = DownloadLeaseService::handle(['ticket' => $ticket, 'offset' => 0], 'U2');
        $this->assertSame(401, $other['status']);
        $this->assertStringContainsString('主体不匹配', (string)$other['json']['message']);
        // 主体匹配后才进入资源查找（NO_SUCH_FILE → 404），证明绑定检查的位置正确。
        $owner = DownloadLeaseService::handle(['ticket' => $ticket, 'offset' => 0], 'U1');
        $this->assertSame(404, $owner['status']);
    }

    public function testBucketKeyIsBoundToSubjectAndFileNotTicket(): void
    {
        $a = ['jti' => 'jti-a', 'file_id' => 'F1'];
        $b = ['jti' => 'jti-b', 'file_id' => 'F1'];
        $this->assertSame(
            DownloadLeaseService::bucketKey($a, 'U1'),
            DownloadLeaseService::bucketKey($b, 'U1')
        );
        $this->assertNotSame(
            DownloadLeaseService::bucketKey($a, 'U1'),
            DownloadLeaseService::bucketKey($a, 'U2')
        );
        $this->assertNotSame(
            DownloadLeaseService::bucketKey($a, 'U1'),
            DownloadLeaseService::bucketKey(['jti' => 'jti-a', 'file_id' => 'F2'], 'U1')
        );
        $this->assertStringContainsString('ip:', DownloadLeaseService::bucketKey($a, null));
    }

    public function testLeaseGrantLuaAdvancesProgressAndRejectsStaleOffset(): void
    {
        $jti = 'grant-' . bin2hex(random_bytes(4));
        $progressKey = $this->trackKey(DownloadLeaseService::progressKey($jti));
        $bucketKey = $this->trackKey('csd:dl:rate:unit-' . bin2hex(random_bytes(4)));
        DownloadLeaseService::initProgress($jti, 60);
        $now = (int)(microtime(true) * 1000);
        $first = DownloadLeaseService::consumeLeaseGrant(
            $progressKey, $bucketKey, 1024, 4096, 4096, 1024, 0, false, $now, 60
        );
        $this->assertFalse($first['conflict']);
        $this->assertGreaterThan(0, $first['grant']);
        $this->assertSame((string)(0 + $first['grant']), (string)RedisClient::connection()->get($progressKey));
        // 票据 hi 仍是 0 的旧票据复用：Lua 原子进度已推进 → conflict。
        $stale = DownloadLeaseService::consumeLeaseGrant(
            $progressKey, $bucketKey, 1024, 4096, 4096, 1024, 0, false, $now, 60
        );
        $this->assertTrue($stale['conflict']);
        $this->assertSame(0, $stale['grant']);
        // 不限速分支也推进进度，且空桶键不影响原子性。
        $next = (int)$first['grant'];
        $vip = DownloadLeaseService::consumeLeaseGrant(
            $progressKey, '', 1024, 4096, 4096, 1, $next, true, $now, 60
        );
        $this->assertFalse($vip['conflict']);
        $this->assertSame(4096, $vip['grant']);
        $this->assertSame((string)($next + 4096), (string)RedisClient::connection()->get($progressKey));
    }

    public function testRenewCapFollowsTicketDeclarationInsteadOfFixed600(): void
    {
        // 100 MB 文件的合法续租上限远大于 600，审计不得按固定阈值误报。
        $expected = DownloadLeaseService::maxRenewFor(104857600);
        $this->assertGreaterThan(DownloadLeaseService::MAX_RENEW, $expected);
        $this->assertSame($expected, DownloadLeaseService::renewCapOf([
            'size' => 104857600, 'max_renew' => $expected,
        ]));
        $this->assertSame(9999, DownloadLeaseService::renewCapOf([
            'size' => 10, 'max_renew' => 9999,
        ]));
        $this->assertSame($expected, DownloadLeaseService::renewCapOf(['size' => 104857600]));
    }

    public function testLeaseGrantFailsClosedWhenRedisUnavailable(): void
    {
        $previousPort = getenv('CLOUD_REDIS_PORT');
        putenv('CLOUD_REDIS_PORT=1');
        RedisClient::reset();
        try {
            $result = DownloadLeaseService::consumeLeaseGrant(
                'csd:dl:prog:unavailable', '', 1024, 4096, 4096, 1024, 0, true, 1000, 60
            );
            $this->assertTrue($result['unavailable']);
            $this->assertFalse($result['conflict']);
            $this->assertSame(0, $result['grant']);
        } finally {
            if ($previousPort === false) {
                putenv('CLOUD_REDIS_PORT');
            } else {
                putenv('CLOUD_REDIS_PORT=' . $previousPort);
            }
            RedisClient::reset();
        }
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

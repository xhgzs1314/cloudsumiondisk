<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\MultiKeyRepository;
use App\Services\DownloadLeaseService;
use App\Services\MultiKeyService;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\MultiKeyCrypto;
use App\Support\RateLimiter;
use App\Support\RedisClient;
use PHPUnit\Framework\TestCase;

/**
 * 多匙（MultiKey）V1 测试矩阵 T-01~T-15（K-09，MK-SPEC §5.10）
 *
 * 测试自起独立进程：
 *  - 独立见证签名服务（bin/mk-witnessd.php，分别持 sk_B1 / sk_B2，测试进程只拿到 pk_B）；
 *  - Mock S3（tests/tools/mock-s3.php，用于 T-12 认证后取得真实租约首包结构）。
 * 测试结束清理文件行、策略、撤销记录、对象与临时密钥文件。
 */
final class MultiKeyV1Test extends TestCase
{
    private static string $fileId = '';
    private static string $ownerUid = 'AC2026';
    private static string $objectKey = '';
    private static int $fileSize = 65536;
    private static int $mockPort = 0;
    private static int $witness1Port = 0;
    private static int $witness2Port = 0;
    /** @var array<string,mixed> */
    private static array $witness1 = [];
    /** @var array<string,mixed> */
    private static array $witness2 = [];
    /** @var array<int,resource> */
    private static array $procs = [];
    /** @var array<int,string> */
    private static array $tmpFiles = [];
    /** @var array<string,bool> */
    private static array $trackedKids = [];
    private static ?string $origWitnessUrl = null;
    /** @var array<string,string|false> */
    private static array $origEnv = [];
    private static string $objectPath = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $tmpDir = CSD_ROOT . '/storage/test-tmp';
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0777, true);
        }
        $stamp = bin2hex(random_bytes(4));
        self::$fileId = 'MKV1' . strtoupper($stamp);
        self::$objectKey = 'mkv1-test-object-' . $stamp;
        self::$ownerUid = 'AC2026';

        // Mock S3（桶名固定 csdtest，对象直接写入其落盘目录）
        self::$mockPort = self::freePort();
        $mockLog = $tmpDir . '/mk-mock-' . $stamp . '.log';
        self::startServer(['-S', '127.0.0.1:' . self::$mockPort, 'tests/tools/mock-s3.php'], null, $mockLog);
        self::waitPort(self::$mockPort);
        $objectsDir = CSD_ROOT . '/storage/test-mock-s3/objects';
        if (!is_dir($objectsDir)) {
            @mkdir($objectsDir, 0777, true);
        }
        self::$objectPath = $objectsDir . '/' . hash('sha256', 'csdtest' . "\0" . self::$objectKey);
        file_put_contents(self::$objectPath, str_repeat('MKV1', (int)(self::$fileSize / 4)));

        // 两个独立见证根（sk_B 只写入临时密钥文件，交给独立见证进程；本进程只保留 pk_B）
        self::$witness1 = self::prepareWitness($tmpDir, $stamp . '-b1');
        self::$witness2 = self::prepareWitness($tmpDir, $stamp . '-b2');
        self::$witness1Port = self::$witness1['port'];
        self::$witness2Port = self::$witness2['port'];

        // 环境覆盖：S3 指向 mock，见证 URL 指向 witness1（保存原值以便恢复）
        self::$origEnv = [
            'CSD_S3_ENDPOINT' => getenv('CSD_S3_ENDPOINT'),
            'CSD_S3_BUCKET' => getenv('CSD_S3_BUCKET'),
            'CSD_S3_ACCESS_KEY' => getenv('CSD_S3_ACCESS_KEY'),
            'CSD_S3_SECRET_KEY' => getenv('CSD_S3_SECRET_KEY'),
            'CSD_S3_REGION' => getenv('CSD_S3_REGION'),
            'CSD_S3_FORCE' => getenv('CSD_S3_FORCE'),
            'CSD_MK_WITNESS_URL' => getenv('CSD_MK_WITNESS_URL'),
        ];
        putenv('CSD_S3_ENDPOINT=http://127.0.0.1:' . self::$mockPort);
        putenv('CSD_S3_BUCKET=csdtest');
        putenv('CSD_S3_ACCESS_KEY=test-key');
        putenv('CSD_S3_SECRET_KEY=test-secret');
        putenv('CSD_S3_REGION=rainyun');
        putenv('CSD_S3_FORCE=1');
        $w1 = getenv('CSD_MK_WITNESS_URL');
        self::$origWitnessUrl = $w1 === false ? null : (string)$w1;
        putenv('CSD_MK_WITNESS_URL=http://127.0.0.1:' . self::$witness1Port . '/sign');

        // 测试文件行（s3 记录 + 精确大小 0.0625 MB = 65536B）
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM `files` WHERE `id` = ?')->execute([self::$fileId]);
        $ins = $pdo->prepare(
            'INSERT INTO `files` (`id`,`names`,`pwd`,`froms`,`timei`,`asets`,`numd`,`isdic`,`sizes`,`tags`,`hide_in_space`)'
            . ' VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        );
        $ins->execute([
            self::$fileId, 'multikey-v1-test.bin', 'null', self::$ownerUid, date('Y-m-d H:i:s'),
            's3::>' . self::$objectKey, -1, '/', self::$fileSize / 1048576, '', 0,
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        try {
            $pdo = Database::pdo();
            $pdo->prepare('DELETE FROM `files` WHERE `id` = ?')->execute([self::$fileId]);
            $pdo->prepare('DELETE FROM `mk_policies` WHERE `file_id` = ?')->execute([self::$fileId]);
            foreach (array_keys(self::$trackedKids) as $kidA) {
                $pdo->prepare('DELETE FROM `mk_revocations` WHERE `kid_a` = ?')->execute([$kidA]);
            }
        } catch (\Throwable $e) {
            // ignore cleanup failure
        }
        try {
            $redis = RedisClient::connection();
            foreach ((array)$redis->keys('csd:mk:*') as $key) {
                $redis->del((string)$key);
            }
            foreach ((array)$redis->keys('sec:rl:mk_*') as $key) {
                $redis->del((string)$key);
            }
        } catch (\Throwable $e) {
            // ignore
        }
        if (self::$objectPath !== '' && is_file(self::$objectPath)) {
            @unlink(self::$objectPath);
        }
        foreach (self::$tmpFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        foreach (self::$procs as $proc) {
            if (is_resource($proc)) {
                @proc_terminate($proc);
                @proc_close($proc);
            }
        }
        foreach (self::$origEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        RedisClient::reset();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('CSD_MK_WITNESS_URL=http://127.0.0.1:' . self::$witness1Port . '/sign');
        RedisClient::reset();
        // 清理本类限流窗口，保证重复运行稳定
        foreach (['mk_challenge', 'mk_btoken', 'mk_auth'] as $scope) {
            RateLimiter::reset($scope, '|0.0.0.0');
            RateLimiter::reset($scope, self::$ownerUid . '|0.0.0.0');
        }
    }

    // ---------------- 基础设施 ----------------

    private static function freePort(): int
    {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException('cannot allocate free port: ' . $errstr);
        }
        $name = (string)stream_socket_get_name($sock, false);
        fclose($sock);
        return (int)substr($name, strrpos($name, ':') + 1);
    }

    private static function waitPort(int $port, int $tries = 80): bool
    {
        for ($i = 0; $i < $tries; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($fp)) {
                fclose($fp);
                return true;
            }
            usleep(100000);
        }
        return false;
    }

    /** @param array<int,string> $args */
    private static function startServer(array $args, ?array $env, string $logFile): void
    {
        $cmd = array_merge([PHP_BINARY], $args);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']];
        $proc = proc_open($cmd, $descriptors, $pipes, CSD_ROOT, $env);
        if (!is_resource($proc)) {
            throw new \RuntimeException('failed to start server: ' . implode(' ', $cmd));
        }
        @fclose($pipes[0]);
        self::$procs[] = $proc;
    }

    /** @return array{pk_b:string,port:int,url:string} */
    private static function prepareWitness(string $tmpDir, string $tag): array
    {
        $out = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CSD_ROOT . '/bin/mk-keygen.php') . ' keygen --role=B', $out, $code);
        $data = json_decode(trim(implode("\n", $out)), true);
        if ($code !== 0 || !is_array($data) || empty($data['sk_b']) || empty($data['pk_b'])) {
            throw new \RuntimeException('failed to generate witness key');
        }
        $keyFile = $tmpDir . '/mk-witness-' . $tag . '.key';
        file_put_contents($keyFile, json_encode(['sk_b' => $data['sk_b']], JSON_UNESCAPED_SLASHES));
        self::$tmpFiles[] = $keyFile;
        $port = self::freePort();
        $env = getenv();
        $env['CSD_MK_WITNESS_SK_FILE'] = $keyFile;
        $env['CSD_MK_WITNESS_TOKEN'] = '';
        self::startServer(['-S', '127.0.0.1:' . $port, 'bin/mk-witnessd.php'], $env, $tmpDir . '/mk-witness-' . $tag . '.log');
        if (!self::waitPort($port)) {
            throw new \RuntimeException('witness server did not start');
        }
        return ['pk_b' => (string)$data['pk_b'], 'port' => $port, 'url' => 'http://127.0.0.1:' . $port . '/sign'];
    }

    /** @return array{sk:string,pk:string,sk_b64:string,pk_b64:string} */
    private function keypair(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $sk = substr($pair, 0, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        $pk = substr($pair, -SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        return [
            'sk' => $sk,
            'pk' => $pk,
            'sk_b64' => MultiKeyCrypto::b64urlEncode($sk),
            'pk_b64' => MultiKeyCrypto::b64urlEncode($pk),
        ];
    }

    private function installPolicy(array $a, string $pkBB64): array
    {
        $repo = new MultiKeyRepository();
        $pkARaw = $a['pk'];
        $pkBRaw = MultiKeyCrypto::b64urlDecode($pkBB64);
        $this->assertNotNull($pkBRaw);
        $kidA = MultiKeyCrypto::kidOf($pkARaw, 'A');
        $kidB = MultiKeyCrypto::kidOf((string)$pkBRaw, 'B');
        self::$trackedKids[$kidA] = true;
        $algo = MultiKeyCrypto::deriveAlgo($pkARaw, self::$fileId, $kidA);
        $repo->savePolicy(
            self::$fileId,
            self::$ownerUid,
            $kidA,
            $kidB,
            $a['pk_b64'],
            $pkBB64,
            (string)$algo['family']
        );
        return [
            'a' => $a,
            'pk_a_raw' => $pkARaw,
            'pk_a' => $a['pk_b64'],
            'kid_a' => $kidA,
            'pk_b' => $pkBB64,
            'pk_b_raw' => (string)$pkBRaw,
            'kid_b' => $kidB,
            'algo' => $algo,
        ];
    }

    private function makeCert(array $policy, array $channel, string $ch, array $caveats = [], bool $removeFileId = false): array
    {
        $caveatData = ['file_id' => self::$fileId, 'max_bytes' => 0];
        if ($removeFileId) {
            unset($caveatData['file_id']);
        }
        foreach ($caveats as $k => $v) {
            $caveatData[$k] = $v;
        }
        $now = time();
        $cert = [
            'v' => 1,
            'pol_a' => $policy['kid_a'],
            'ch' => $ch,
            'pk_c' => $channel['pk_b64'],
            'cap' => ['download'],
            'rule_bits' => $policy['algo']['rule_bits'],
            'nbf' => $now - 10,
            'exp' => $now + 3600,
            'caveats' => $caveatData,
        ];
        $sig = MultiKeyCrypto::signDetached(MultiKeyCrypto::canonical($cert), $policy['a']['sk']);
        $cert['sig_a'] = MultiKeyCrypto::b64urlEncode($sig);
        return $cert;
    }

    private function challenge(string $ch, string $pkCB64): array
    {
        $pkCRaw = MultiKeyCrypto::b64urlDecode($pkCB64);
        $this->assertNotNull($pkCRaw);
        $res = MultiKeyService::issueChallenge(self::$fileId, $ch, (string)$pkCRaw, null);
        $this->assertSame(200, $res['status'], 'challenge failed: ' . json_encode($res['json'], JSON_UNESCAPED_UNICODE));
        return $res['json'];
    }

    private function buildProof(array $policy, array $challenge, array $cert, array $channel, array $overrides = [], ?string $signingSk = null): array
    {
        $n = (string)$challenge['challenge'];
        $S = (string)$challenge['S'];
        $ch = (string)($overrides['ch'] ?? $cert['ch']);
        $ts = array_key_exists('ts', $overrides) ? (int)$overrides['ts'] : time();
        $feat = MultiKeyCrypto::feature(
            (int)$challenge['algo']['featureScheme'],
            $challenge['algo'],
            $n,
            $policy['pk_a_raw'],
            $ch,
            $ts
        );
        $proof = [
            'n' => $n,
            'kid_a' => (string)$challenge['kid_a'],
            'kid_b' => (string)$challenge['kid_b'],
            'file_id' => (string)$challenge['B_token']['file_id'],
            'ch' => $ch,
            'S' => $S,
            'cert_id' => MultiKeyCrypto::certId($cert),
            'ts' => $ts,
            'feat' => $feat,
        ];
        foreach ($overrides as $k => $v) {
            $proof[$k] = $v;
        }
        $sig = MultiKeyCrypto::signDetached(MultiKeyCrypto::canonical($proof), $signingSk ?? $channel['sk']);
        $proof['sig'] = MultiKeyCrypto::b64urlEncode($sig);
        return $proof;
    }

    private function buildBody(array $challenge, array $cert, array $proof, string $ch): array
    {
        return [
            'f' => Crypto::encodeId(self::$fileId),
            'ch' => $ch,
            'challenge' => (string)$challenge['challenge'],
            'B_token' => $challenge['B_token'],
            'cert' => $cert,
            'proof' => $proof,
        ];
    }

    /** @return array{status:int,json:array<string,mixed>} */
    private function authorize(array $policy, string $ch, array $cert, array $channel, array $proofOverrides = [], ?string $signingSk = null): array
    {
        $challenge = $this->challenge($ch, $channel['pk_b64']);
        $proof = $this->buildProof($policy, $challenge, $cert, $channel, $proofOverrides, $signingSk);
        return MultiKeyService::authenticate($this->buildBody($challenge, $cert, $proof, $ch), null);
    }

    private function auditCount(string $action, ?string $targetId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM `audit_log` WHERE `action` = ?';
        $params = [$action];
        if ($targetId !== null) {
            $sql .= ' AND `target_id` = ?';
            $params[] = $targetId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /** @param callable():mixed $fn */
    private function withWitness(string $url, callable $fn): mixed
    {
        $prev = getenv('CSD_MK_WITNESS_URL');
        putenv('CSD_MK_WITNESS_URL=' . $url);
        try {
            return $fn();
        } finally {
            if ($prev === false) {
                putenv('CSD_MK_WITNESS_URL');
            } else {
                putenv('CSD_MK_WITNESS_URL=' . $prev);
            }
        }
    }

    // ---------------- T-01 ~ T-15 ----------------

    /** T-01 攻击者拥有全部公开材料但无 sk_c、无现场票据，伪造 proof → 401 */
    public function testT01AttackerWithoutChannelKeyOrBTokenIsRejected(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $victim = $this->keypair();
        $cert = $this->makeCert($policy, $victim, 'ch-t01');
        $challenge = $this->challenge('ch-t01', $victim['pk_b64']);
        $attacker = $this->keypair();
        // 攻击者无 sk_c：用自造密钥签名 proof
        $proof = $this->buildProof($policy, $challenge, $cert, $victim, [], $attacker['sk']);
        $res = MultiKeyService::authenticate($this->buildBody($challenge, $cert, $proof, 'ch-t01'), null);
        $this->assertSame(401, $res['status']);
        $this->assertSame(MultiKeyService::MSG_INVALID, $res['json']['message']);
        $this->assertArrayNotHasKey('ticket', $res['json']);

        // 无 B 半现场票据（缺 B_token）同样拒绝
        $body = $this->buildBody($challenge, $cert, $proof, 'ch-t01');
        unset($body['B_token']);
        $res2 = MultiKeyService::authenticate($body, null);
        $this->assertSame(401, $res2['status']);
    }

    /** T-02 同一 pk_A 下 3 个不同渠道 sk_c 全部通过（多匙语义） */
    public function testT02ThreeIndependentChannelsUnderOnePolicyAllPass(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        for ($i = 1; $i <= 3; $i++) {
            $channel = $this->keypair();
            $ch = 'ch-t02-' . $i;
            $cert = $this->makeCert($policy, $channel, $ch);
            $res = $this->authorize($policy, $ch, $cert, $channel);
            $this->assertSame(200, $res['status'], 'channel ' . $i . ' failed: ' . json_encode($res['json'], JSON_UNESCAPED_UNICODE));
            $this->assertTrue((bool)$res['json']['success']);
            $this->assertSame('range-lease', (string)($res['json']['mode'] ?? ''));
            $this->assertNotEmpty($res['json']['ticket'] ?? '');
        }
        $this->assertGreaterThanOrEqual(3, $this->auditCount('mk_auth_ok', self::$fileId));
    }

    /** T-03 重放同一 challenge/proof/B_token → 409 */
    public function testT03ReplayOfChallengeAndProofIsRejected(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $cert = $this->makeCert($policy, $channel, 'ch-t03');
        $challenge = $this->challenge('ch-t03', $channel['pk_b64']);
        $proof = $this->buildProof($policy, $challenge, $cert, $channel);
        $body = $this->buildBody($challenge, $cert, $proof, 'ch-t03');
        $first = MultiKeyService::authenticate($body, null);
        $this->assertSame(200, $first['status']);
        $replay = MultiKeyService::authenticate($body, null);
        $this->assertSame(409, $replay['status']);
        $this->assertSame(MultiKeyService::MSG_EXPIRED, $replay['json']['message']);
    }

    /** T-04 篡改 A_attest.cap/caveats/pk_c/sig_a 或 B_token.sig_b → 401 */
    public function testT04TamperedCertOrBTokenIsRejected(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $cert = $this->makeCert($policy, $channel, 'ch-t04');
        $challenge = $this->challenge('ch-t04', $channel['pk_b64']);
        $proof = $this->buildProof($policy, $challenge, $cert, $channel);
        $baseBody = $this->buildBody($challenge, $cert, $proof, 'ch-t04');

        $variants = [];
        $v = $baseBody;
        $v['cert']['cap'] = ['view'];
        $variants['cap'] = $v;
        $v = $baseBody;
        $v['cert']['caveats']['max_bytes'] = 999;
        $variants['caveats'] = $v;
        $v = $baseBody;
        $v['cert']['pk_c'] = $this->keypair()['pk_b64'];
        $variants['pk_c'] = $v;
        $v = $baseBody;
        $v['cert']['sig_a'] = $this->flipB64Tail((string)$v['cert']['sig_a']);
        $variants['sig_a'] = $v;
        $v = $baseBody;
        $v['B_token']['sig_b'] = $this->flipB64Tail((string)$v['B_token']['sig_b']);
        $variants['sig_b'] = $v;

        foreach ($variants as $name => $body) {
            $res = MultiKeyService::authenticate($body, null);
            $this->assertSame(401, $res['status'], 'variant ' . $name . ' should be 401, got ' . $res['status']);
            $this->assertSame(MultiKeyService::MSG_INVALID, $res['json']['message']);
        }
    }

    private function flipB64Tail(string $s): string
    {
        $last = substr($s, -1);
        $replacement = $last === 'A' ? 'B' : 'A';
        return substr($s, 0, -1) . $replacement;
    }

    /** T-05 放大 caveat（删 file_id、跨文件使用）→ 401 */
    public function testT05CaveatAmplificationIsRejected(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        // 删除 caveats.file_id（即便由合法 sk_A 签名也违反必填 caveat）
        $certNoFile = $this->makeCert($policy, $channel, 'ch-t05a', [], true);
        $res = $this->authorize($policy, 'ch-t05a', $certNoFile, $channel);
        $this->assertSame(401, $res['status']);

        // 证书绑定其它文件（跨文件使用）
        $certOther = $this->makeCert($policy, $channel, 'ch-t05b', ['file_id' => 'OTHER-FILE']);
        $res2 = $this->authorize($policy, 'ch-t05b', $certOther, $channel);
        $this->assertSame(401, $res2['status']);
    }

    /** T-06 换 pk_A 或 pk_B（新 kid）后旧凭证失效；新渠道成功 */
    public function testT06RotationOfEitherRootInvalidatesOldCredentials(): void
    {
        $a1 = $this->keypair();
        $a2 = $this->keypair();
        $policy1 = $this->installPolicy($a1, self::$witness1['pk_b']);
        $oldChannel = $this->keypair();
        $oldCert = $this->makeCert($policy1, $oldChannel, 'ch-t06-old');
        $oldOk = $this->authorize($policy1, 'ch-t06-old', $oldCert, $oldChannel);
        $this->assertSame(200, $oldOk['status']);

        // 换 pk_A（保留 pk_B1）：旧渠道失败
        $policy2 = $this->installPolicy($a2, self::$witness1['pk_b']);
        $oldAfterA = $this->authorize($policy1, 'ch-t06-old', $oldCert, $oldChannel);
        $this->assertContains($oldAfterA['status'], [401, 403]);
        // 新 A2 渠道成功
        $newChannel = $this->keypair();
        $newCert = $this->makeCert($policy2, $newChannel, 'ch-t06-new');
        $newOk = $this->authorize($policy2, 'ch-t06-new', $newCert, $newChannel);
        $this->assertSame(200, $newOk['status']);

        // 同时换 pk_B（B2，独立见证服务 2）：
        // 先在旧 B1 策略下取得一份尚未核销的旧 B 半凭证，换根后提交必须失效
        $oldChallengeB = $this->challenge('ch-t06-new', $newChannel['pk_b64']);
        $oldProofB = $this->buildProof($policy2, $oldChallengeB, $newCert, $newChannel);
        $oldBodyB = $this->buildBody($oldChallengeB, $newCert, $oldProofB, 'ch-t06-new');
        $policy3 = $this->installPolicy($a2, self::$witness2['pk_b']);
        $oldAfterB = MultiKeyService::authenticate($oldBodyB, null);
        $this->assertContains($oldAfterB['status'], [401, 403]);
        $channel3 = $this->keypair();
        $cert3 = $this->makeCert($policy3, $channel3, 'ch-t06-b2');
        $okB2 = $this->withWitness(
            self::$witness2['url'],
            fn () => $this->authorize($policy3, 'ch-t06-b2', $cert3, $channel3)
        );
        $this->assertSame(200, $okB2['status']);
    }

    /** T-07 撤销单张 A_attest 只影响该渠道，其余渠道仍通过 */
    public function testT07RevokingOneCertOnlyAffectsThatChannel(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $c1 = $this->keypair();
        $c2 = $this->keypair();
        $cert1 = $this->makeCert($policy, $c1, 'ch-t07-1');
        $cert2 = $this->makeCert($policy, $c2, 'ch-t07-2');
        $this->assertSame(200, $this->authorize($policy, 'ch-t07-1', $cert1, $c1)['status']);
        $this->assertSame(200, $this->authorize($policy, 'ch-t07-2', $cert2, $c2)['status']);

        $repo = new MultiKeyRepository();
        $certId1 = MultiKeyCrypto::certId($cert1);
        $this->assertTrue($repo->revoke($policy['kid_a'], $certId1, 'ch-t07-1', 'test-revoke'));
        $revoked = $this->authorize($policy, 'ch-t07-1', $cert1, $c1);
        $this->assertSame(403, $revoked['status']);
        $this->assertSame(MultiKeyService::MSG_UNAVAILABLE, $revoked['json']['message']);
        $stillOk = $this->authorize($policy, 'ch-t07-2', $cert2, $c2);
        $this->assertSame(200, $stillOk['status']);
    }

    /** T-08 服务端重算 feat 与提交值不一致 → 401 */
    public function testT08FeatMismatchIsRejected(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $cert = $this->makeCert($policy, $channel, 'ch-t08');
        $challenge = $this->challenge('ch-t08', $channel['pk_b64']);
        $badFeat = str_repeat('0', 64);
        $proof = $this->buildProof($policy, $challenge, $cert, $channel, ['feat' => $badFeat]);
        $res = MultiKeyService::authenticate($this->buildBody($challenge, $cert, $proof, 'ch-t08'), null);
        $this->assertSame(401, $res['status']);
        $this->assertSame(MultiKeyService::MSG_INVALID, $res['json']['message']);
    }

    /** T-09 弱绑定 IP/UA 变化 → 放行但产生 mk_anomaly 审计 */
    public function testT09WeakBindingMismatchPassesWithAnomalyAudit(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $cert = $this->makeCert($policy, $channel, 'ch-t09', ['weak_ip' => 'deadbeef', 'weak_ua' => 'cafebabe']);
        $before = $this->auditCount('mk_anomaly', self::$fileId);
        $res = $this->authorize($policy, 'ch-t09', $cert, $channel);
        $this->assertSame(200, $res['status']);
        $this->assertTrue((bool)$res['json']['success']);
        $after = $this->auditCount('mk_anomaly', self::$fileId);
        $this->assertGreaterThan($before, $after);
    }

    /** T-10 Redis 或独立见证服务不可达 → 503，不产生租约、不本地兜底签发 B_token */
    public function testT10UnavailableServicesFailClosedWith503(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $cert = $this->makeCert($policy, $channel, 'ch-t10');

        // 见证服务不可达：challenge 必须 503 且无 B_token/challenge 返回
        $badUrl = 'http://127.0.0.1:1/sign';
        $challengeRes = $this->withWitness($badUrl, fn () => MultiKeyService::issueChallenge(
            self::$fileId,
            'ch-t10',
            MultiKeyCrypto::b64urlDecode($channel['pk_b64']),
            null
        ));
        $this->assertSame(503, $challengeRes['status']);
        $this->assertSame(MultiKeyService::MSG_SERVICE, $challengeRes['json']['message']);
        $this->assertArrayNotHasKey('challenge', $challengeRes['json']);
        $this->assertArrayNotHasKey('B_token', $challengeRes['json']);
        $this->assertArrayNotHasKey('leases', $challengeRes['json']);

        // Redis 不可达：先用正常见证服务取合法 challenge，再断 Redis 调 auth → 503
        $challenge = $this->challenge('ch-t10', $channel['pk_b64']);
        $proof = $this->buildProof($policy, $challenge, $cert, $channel);
        $body = $this->buildBody($challenge, $cert, $proof, 'ch-t10');
        $prevPort = getenv('CLOUD_REDIS_PORT');
        putenv('CLOUD_REDIS_PORT=1');
        RedisClient::reset();
        try {
            $res = MultiKeyService::authenticate($body, null);
            $this->assertSame(503, $res['status']);
            $this->assertSame(MultiKeyService::MSG_SERVICE, $res['json']['message']);
            $this->assertArrayNotHasKey('ticket', $res['json']);
            $this->assertArrayNotHasKey('leases', $res['json']);
        } finally {
            if ($prevPort === false) {
                putenv('CLOUD_REDIS_PORT');
            } else {
                putenv('CLOUD_REDIS_PORT=' . $prevPort);
            }
            RedisClient::reset();
        }
    }

    /** T-11 迁移 006 up/down/up：不丢既有行、表结构恢复 */
    public function testT11Migration006UpDownUpKeepsRows(): void
    {
        $pdo = Database::pdo();
        $userBefore = (int)$pdo->query('SELECT COUNT(*) FROM `user`')->fetchColumn();
        $filesBefore = (int)$pdo->query('SELECT COUNT(*) FROM `files`')->fetchColumn();
        $migration = require CSD_ROOT . '/migrations/006_multikey_v1.php';
        $this->assertIsArray($migration);
        $migration['down']($pdo);
        $tables = $pdo->query("SHOW TABLES LIKE 'mk_%'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotContains('mk_policies', $tables);
        $migration['up']($pdo);
        $tables2 = $pdo->query("SHOW TABLES LIKE 'mk_%'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('mk_policies', $tables2);
        $this->assertContains('mk_revocations', $tables2);
        $cols = $pdo->query('SHOW COLUMNS FROM `mk_policies`')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotContains('sk_a', $cols);
        $this->assertContains('pk_a', $cols);
        $this->assertContains('pk_b', $cols);
        $this->assertSame($userBefore, (int)$pdo->query('SELECT COUNT(*) FROM `user`')->fetchColumn());
        $this->assertSame($filesBefore, (int)$pdo->query('SELECT COUNT(*) FROM `files`')->fetchColumn());
    }

    /** T-12 认证成功后返回结构与现有租约首包同构，transfer.js 可直接消费 */
    public function testT12AuthResponseMatchesLeaseFirstPacketShape(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $cert = $this->makeCert($policy, $channel, 'ch-t12');
        $res = $this->authorize($policy, 'ch-t12', $cert, $channel);
        $this->assertSame(200, $res['status'], json_encode($res['json'], JSON_UNESCAPED_UNICODE));
        $json = $res['json'];
        $this->assertTrue((bool)$json['success']);
        $this->assertSame('range-lease', (string)($json['mode'] ?? ''));
        foreach (['ticket', 'name', 'size', 'offset', 'leases', 'wait_ms', 'eof', 'hi', 'granted'] as $key) {
            $this->assertArrayHasKey($key, $json, 'missing lease packet field: ' . $key);
        }
        $this->assertSame(self::$fileSize, (int)$json['size']);
        $this->assertSame(0, (int)$json['offset']);
        $this->assertSame('multikey-v1-test.bin', (string)$json['name']);
        $this->assertIsArray($json['leases']);
        $this->assertNotEmpty($json['leases']);
        $lease = $json['leases'][0];
        foreach (['offset', 'end', 'bytes', 'range', 'url', 'expires_at'] as $key) {
            $this->assertArrayHasKey($key, $lease, 'missing lease field: ' . $key);
        }
        $this->assertSame(0, (int)$lease['offset']);
        $this->assertStringStartsWith('bytes=0-', (string)$lease['range']);
        $this->assertStringContainsString('X-Amz-Signature=', (string)$lease['url']);
        $payload = DownloadLeaseService::verifyTicket((string)$json['ticket']);
        $this->assertIsArray($payload);
        $this->assertSame(self::$fileId, (string)$payload['file_id']);
        $this->assertSame(self::$fileSize, (int)$payload['size']);

        // 既有续租入口可直接消费该票据
        $next = DownloadLeaseService::handle([
            'ticket' => (string)$json['ticket'],
            'offset' => (string)($json['hi'] ?? self::$fileSize),
        ], null);
        $this->assertSame(200, $next['status']);
        $this->assertTrue((bool)$next['json']['success']);
    }

    /** T-13 逆向开发者产品（拿到 pk_A/pk_B/算法族/A_attest/sk_c）但无 sk_B，离线伪造 B_token → 401 */
    public function testT13ForgedBTokenWithoutSkBIsRejected(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $ch = 'ch-t13';
        $cert = $this->makeCert($policy, $channel, $ch);
        $n = MultiKeyCrypto::b64urlEncode(random_bytes(32));
        $S = MultiKeyCrypto::sessionDigest(self::$fileId, $ch, $n, $channel['pk']);
        $attackerB = $this->keypair();
        $forged = [
            'v' => 1,
            'pol_b' => $policy['kid_b'],
            'file_id' => self::$fileId,
            'ch' => $ch,
            'n' => $n,
            'S' => $S,
            'exp' => time() + 60,
        ];
        $forged['sig_b'] = MultiKeyCrypto::b64urlEncode(
            MultiKeyCrypto::signDetached(MultiKeyCrypto::canonical($forged), $attackerB['sk'])
        );
        $this->assertFalse(MultiKeyCrypto::verifyBToken(
            $forged,
            $policy['pk_b_raw'],
            $policy['kid_b'],
            self::$fileId,
            $ch,
            $n,
            $S
        ));
        // 用真实 sk_c 签 proof（chalenge 未走服务端也足够证明：缺 sk_B 无法构造合法 B_token）
        $challenge = [
            'challenge' => $n,
            'kid_a' => $policy['kid_a'],
            'kid_b' => $policy['kid_b'],
            'S' => $S,
            'B_token' => $forged,
            'algo' => $policy['algo'],
        ];
        $proof = $this->buildProof($policy, $challenge, $cert, $channel);
        $res = MultiKeyService::authenticate($this->buildBody($challenge, $cert, $proof, $ch), null);
        $this->assertSame(401, $res['status']);
        $this->assertSame(MultiKeyService::MSG_INVALID, $res['json']['message']);
    }

    /** T-14 仅有合法 B_token（持 sk_B 侧）但缺 sk_A/sk_c，伪造 A_attest 与 proof → 401 */
    public function testT14ForgedAAttestWithoutSkAIsRejected(): void
    {
        $realA = $this->keypair();
        $policy = $this->installPolicy($realA, self::$witness1['pk_b']);
        $attackerA = $this->keypair();
        $attackerChannel = $this->keypair();
        $ch = 'ch-t14';
        // 服务端用真实见证根签发合法 B_token（绑定攻击者 pk_c）
        $challenge = $this->challenge($ch, $attackerChannel['pk_b64']);
        $forgedCert = [
            'v' => 1,
            'pol_a' => $policy['kid_a'],
            'ch' => $ch,
            'pk_c' => $attackerChannel['pk_b64'],
            'cap' => ['download'],
            'rule_bits' => $policy['algo']['rule_bits'],
            'nbf' => time() - 10,
            'exp' => time() + 3600,
            'caveats' => ['file_id' => self::$fileId, 'max_bytes' => 0],
        ];
        $forgedCert['sig_a'] = MultiKeyCrypto::b64urlEncode(
            MultiKeyCrypto::signDetached(MultiKeyCrypto::canonical($forgedCert), $attackerA['sk'])
        );
        $proof = $this->buildProof($policy, $challenge, $forgedCert, $attackerChannel);
        $res = MultiKeyService::authenticate($this->buildBody($challenge, $forgedCert, $proof, $ch), null);
        $this->assertSame(401, $res['status']);
        $this->assertSame(MultiKeyService::MSG_INVALID, $res['json']['message']);
        $this->assertFalse(MultiKeyCrypto::verifyAAttest(
            $forgedCert,
            $policy['pk_a_raw'],
            $policy['kid_a'],
            self::$fileId,
            $ch
        ));
    }

    /** T-15 两半指向不同 S / pk_c / file_id（S 不一致或 cert_id 不匹配）→ 401 */
    public function testT15CrossLockMismatchIsRejected(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $ch = 'ch-t15';
        $cert = $this->makeCert($policy, $channel, $ch);
        $challenge = $this->challenge($ch, $channel['pk_b64']);

        $variants = [
            'S' => ['S' => str_repeat('a', 64)],
            'cert_id' => ['cert_id' => str_repeat('b', 64)],
            'file_id' => ['file_id' => 'OTHER-FILE'],
            'ch' => ['ch' => 'other-channel'],
            'kid_b' => ['kid_b' => '00000000'],
        ];
        foreach ($variants as $name => $override) {
            $proof = $this->buildProof($policy, $challenge, $cert, $channel, $override);
            $res = MultiKeyService::authenticate($this->buildBody($challenge, $cert, $proof, $ch), null);
            $this->assertSame(401, $res['status'], 'variant ' . $name . ' should be 401');
            $this->assertSame(MultiKeyService::MSG_INVALID, $res['json']['message']);
        }

        // 两半 S 不同：B 半对另一 S 签发合法 B_token（模拟 B 半指向不同 pk_c），
        // 与 A 半证书 pk_c 推导的 sessionDigest 不一致 → 401（互谓交叉锁定拒绝）
        $otherSk = $this->keypair();
        $otherPkC = $otherSk['pk'];
        $n = (string)$challenge['challenge'];
        $wrongS = MultiKeyCrypto::sessionDigest(self::$fileId, $ch, $n, $otherPkC);
        $wrongToken = \App\Services\MultiKeyWitnessClient::issueBToken(self::$fileId, $ch, $n, $wrongS);
        $crossChallenge = $challenge;
        $crossChallenge['B_token'] = $wrongToken;
        $crossChallenge['S'] = $wrongS;
        $crossProof = $this->buildProof($policy, $crossChallenge, $cert, $channel);
        $res2 = MultiKeyService::authenticate(
            $this->buildBody($crossChallenge, $cert, $crossProof, $ch),
            null
        );
        $this->assertSame(401, $res2['status']);
        $this->assertSame(MultiKeyService::MSG_INVALID, $res2['json']['message']);
    }

    /** T-16 challenge 响应下发公开 pk_a 与 server_time，且不泄露任何私钥材料 */
    public function testT16ChallengeExposesPublicPkAAndServerTime(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $before = time();
        $challenge = $this->challenge('ch-t16', $channel['pk_b64']);
        $this->assertSame($policy['pk_a'], (string)($challenge['pk_a'] ?? ''));
        $this->assertSame($policy['kid_a'], (string)($challenge['kid_a'] ?? ''));
        $this->assertSame($policy['kid_b'], (string)($challenge['kid_b'] ?? ''));
        $this->assertIsInt($challenge['server_time'] ?? null);
        $this->assertGreaterThanOrEqual($before, (int)$challenge['server_time']);
        $this->assertLessThanOrEqual(time(), (int)$challenge['server_time']);
        $this->assertArrayNotHasKey('sk_a', $challenge);
        $this->assertArrayNotHasKey('sk_b', $challenge);
        $this->assertArrayNotHasKey('sk_c', $challenge);
        $this->assertSame(64, strlen((string)$challenge['S']));
        $sigB = MultiKeyCrypto::b64urlDecode((string)($challenge['B_token']['sig_b'] ?? ''));
        $this->assertNotNull($sigB);
        $this->assertSame(64, strlen($sigB));
    }

    /** T-17 双根禁止配置同一公钥；合法双根配置可保存 */
    public function testT17SameKeyCannotServeBothRoots(): void
    {
        $a = $this->keypair();
        $res = MultiKeyService::rotatePolicy(self::$fileId, self::$ownerUid, $a['pk_b64'], $a['pk_b64']);
        $this->assertSame(400, $res['status']);
        $this->assertFalse((bool)$res['json']['success']);
        $this->assertStringContainsString('不能相同', (string)$res['json']['message']);

        $b = $this->keypair();
        $ok = MultiKeyService::rotatePolicy(self::$fileId, self::$ownerUid, $a['pk_b64'], $b['pk_b64']);
        $this->assertSame(200, $ok['status']);
        $this->assertTrue((bool)$ok['json']['success']);
        $this->assertSame($a['pk_b64'], (string)($ok['json']['policy']['pk_a'] ?? ''));
        $this->assertSame($b['pk_b64'], (string)($ok['json']['policy']['pk_b'] ?? ''));
        self::$trackedKids[MultiKeyCrypto::kidOf($a['pk'], 'A')] = true;
    }

    /** T-18 A_attest 的 cap 严格为 ["download"]，caveats 字段类型与取值受控 */
    public function testT18CertificateCapAndCaveatsAreStrictlyValidated(): void
    {
        $a = $this->keypair();
        $policy = $this->installPolicy($a, self::$witness1['pk_b']);
        $channel = $this->keypair();
        $ch = 'ch-t18';
        $now = time();
        $sign = function (array $cert, array $signKey): array {
            $sig = MultiKeyCrypto::signDetached(MultiKeyCrypto::canonical($cert), $signKey['sk']);
            $cert['sig_a'] = MultiKeyCrypto::b64urlEncode($sig);
            return $cert;
        };
        $base = [
            'v' => 1,
            'pol_a' => $policy['kid_a'],
            'ch' => $ch,
            'pk_c' => $channel['pk_b64'],
            'cap' => ['download'],
            'rule_bits' => $policy['algo']['rule_bits'],
            'nbf' => $now - 10,
            'exp' => $now + 3600,
            'caveats' => ['file_id' => self::$fileId, 'max_bytes' => 0],
        ];
        $extraCap = $base;
        $extraCap['cap'] = ['download', 'upload'];
        $this->assertFalse(MultiKeyCrypto::verifyAAttest(
            $sign($extraCap, $a),
            $policy['pk_a_raw'],
            $policy['kid_a'],
            self::$fileId,
            $ch
        ));
        $badMaxBytes = $base;
        $badMaxBytes['caveats'] = ['file_id' => self::$fileId, 'max_bytes' => '0'];
        $this->assertFalse(MultiKeyCrypto::verifyAAttest(
            $sign($badMaxBytes, $a),
            $policy['pk_a_raw'],
            $policy['kid_a'],
            self::$fileId,
            $ch
        ));
        $unknownCaveat = $base;
        $unknownCaveat['caveats'] = ['file_id' => self::$fileId, 'max_bytes' => 0, 'expires_extra' => 1];
        $this->assertFalse(MultiKeyCrypto::verifyAAttest(
            $sign($unknownCaveat, $a),
            $policy['pk_a_raw'],
            $policy['kid_a'],
            self::$fileId,
            $ch
        ));
        $badWeak = $base;
        $badWeak['caveats'] = ['file_id' => self::$fileId, 'max_bytes' => 0, 'weak_ip' => 'ZZZZ'];
        $this->assertFalse(MultiKeyCrypto::verifyAAttest(
            $sign($badWeak, $a),
            $policy['pk_a_raw'],
            $policy['kid_a'],
            self::$fileId,
            $ch
        ));
        $valid = $this->makeCert($policy, $channel, $ch);
        $this->assertTrue(MultiKeyCrypto::verifyAAttest(
            $valid,
            $policy['pk_a_raw'],
            $policy['kid_a'],
            self::$fileId,
            $ch
        ));
    }
}

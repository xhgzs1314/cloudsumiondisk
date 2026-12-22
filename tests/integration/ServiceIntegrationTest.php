<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\AuditRepository;
use App\Repositories\CdkRepository;
use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\OrderRepository;
use App\Repositories\ReportRepository;
use App\Repositories\ShareRepository;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\CdkService;
use App\Services\FileService;
use App\Services\MailService;
use App\Services\PaymentService;
use App\Services\QuotaService;
use App\Services\ReportService;
use App\Services\ShareService;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Password;
use App\Support\RedisClient;
use App\Support\Session;
use PHPUnit\Framework\TestCase;

final class ServiceIntegrationTest extends TestCase
{
    private \PDO $pdo;
    /** @var array<int,string> */
    private array $userIds = [];
    /** @var array<int,string> */
    private array $dirIds = [];
    /** @var array<int,string> */
    private array $fileIds = [];
    /** @var array<int,string> */
    private array $cdkCodes = [];
    /** @var array<int,string> */
    private array $orderNos = [];
    /** @var array<int,string> */
    private array $shareTokens = [];
    /** @var array<int,string> */
    private array $auditActions = [];

    protected function setUp(): void
    {
        $this->pdo = Database::pdo();
    }

    protected function tearDown(): void
    {
        $pdo = $this->pdo;
        $in = static function (array $values): string {
            return implode(',', array_fill(0, max(1, count($values)), '?'));
        };
        if ($this->fileIds) {
            $stmt = $pdo->prepare('DELETE FROM `files` WHERE `id` IN (' . $in($this->fileIds) . ')');
            $stmt->execute($this->fileIds);
            $stmt = $pdo->prepare('DELETE FROM `files` WHERE `froms` IN (' . $in($this->userIds ?: ['_none_']) . ')');
            $stmt->execute($this->userIds ?: ['_none_']);
        }
        if ($this->dirIds) {
            $stmt = $pdo->prepare('DELETE FROM `dic` WHERE `id` IN (' . $in($this->dirIds) . ')');
            $stmt->execute($this->dirIds);
        }
        if ($this->userIds) {
            $stmt = $pdo->prepare('DELETE FROM `user` WHERE `id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `report` WHERE `userid` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE i FROM `share_link_items` i JOIN `shares` s ON s.id = i.share_id WHERE s.user_id IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `shares` WHERE `user_id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `share_spaces` WHERE `user_id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `dic` WHERE `froms` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            foreach ($this->userIds as $uid) {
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
                $shrDir = CSD_STORAGE_PATH . '/uploads/' . $uid;
                if (is_dir($shrDir)) {
                    @unlink($shrDir . '/drivenormalpz.afikconfig');
                    @rmdir($shrDir);
                }
            }
        }
        if ($this->cdkCodes) {
            $stmt = $pdo->prepare('DELETE FROM `cdk` WHERE `cdk` IN (' . $in($this->cdkCodes) . ')');
            $stmt->execute($this->cdkCodes);
        }
        if ($this->orderNos) {
            $stmt = $pdo->prepare('DELETE FROM `orders` WHERE `orders` IN (' . $in($this->orderNos) . ')');
            $stmt->execute($this->orderNos);
        }
        if ($this->shareTokens) {
            $stmt = $pdo->prepare('DELETE i FROM `share_link_items` i JOIN `shares` s ON s.id = i.share_id WHERE s.token IN (' . $in($this->shareTokens) . ')');
            $stmt->execute($this->shareTokens);
            $stmt = $pdo->prepare('DELETE FROM `shares` WHERE `token` IN (' . $in($this->shareTokens) . ')');
            $stmt->execute($this->shareTokens);
        }
        foreach ($this->auditActions as $action) {
            $stmt = $pdo->prepare('DELETE FROM `audit_log` WHERE `action` = ?');
            $stmt->execute([$action]);
        }
        if ($this->userIds) {
            $stmt = $pdo->prepare('DELETE FROM `audit_log` WHERE `actor_id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
        }
    }

    private function makeUser(float $capacity = 10.0, float $capacityed = 0.0, string $vip = '1970-01-01 00:00:00'): string
    {
        $uid = 'T' . strtoupper(bin2hex(random_bytes(5)));
        $this->userIds[] = $uid;
        (new UserRepository())->create([
            'id' => $uid,
            'username' => 'u_' . strtolower($uid),
            'password' => Password::hash('secret123'),
            'bdmail' => strtolower($uid) . '@example.com',
            'capacity' => $capacity,
            'rate' => 10,
            'rated' => 0,
            'capacityed' => $capacityed,
            'vip' => $vip,
            'qddate' => '1970-01-01 00:00:00',
        ]);
        return $uid;
    }

    public function testUserRepositoryCrud(): void
    {
        $repo = new UserRepository();
        $uid = $this->makeUser();
        $row = $repo->findById($uid);
        $this->assertNotNull($row);
        $this->assertSame('u_' . strtolower($uid), $row['username']);
        $this->assertNotNull($repo->findByUsername('u_' . strtolower($uid)));

        $repo->updatePassword($uid, Password::hash('newpass123'));
        $row = $repo->findById($uid);
        $this->assertTrue(Password::verify('newpass123', $row['password']));

        $this->assertTrue($repo->updateProfileField($uid, 'capacity', 20.5, ['capacity', 'rate', 'vip']));
        $this->assertFalse($repo->updateProfileField($uid, 'password', 'x', ['capacity', 'rate', 'vip']));
        $this->assertEquals(20.5, (float)$repo->findById($uid)['capacity']);

        $repo->delete($uid);
        $this->assertNull($repo->findById($uid));
    }

    public function testFileAndDirectoryLifecycleRefundsQuota(): void
    {
        $uid = $this->makeUser(10.0, 1.0);
        $dirRepo = new DirectoryRepository();
        $fileRepo = new FileRepository();

        $rootRes = FileService::createDirectory($uid, '项目卷宗', '/');
        $this->assertTrue($rootRes['success']);
        $rootId = $rootRes['message'];
        $this->dirIds[] = $rootId;
        $childRes = FileService::createDirectory($uid, '子卷', $rootId);
        $this->assertTrue($childRes['success']);
        $childId = $childRes['message'];
        $this->dirIds[] = $childId;
        $this->assertFalse(FileService::createDirectory($uid, '../bad', '/')['success']);

        $this->assertTrue(FileService::renameDirectory($uid, $childId, '子卷-改名')['success']);
        $this->assertFalse(FileService::renameDirectory($uid, 'missing', 'x')['success']);

        $fid = 'TF' . strtoupper(bin2hex(random_bytes(4)));
        $this->fileIds[] = $fid;
        $fileRepo->insert([
            'id' => $fid, 'names' => 'data.bin', 'pwd' => 'null', 'froms' => $uid,
            'timei' => date('Y-m-d H:i:s'), 'asets' => $uid . '/' . $fid . '_data.bin',
            'numd' => -1, 'isdic' => $childId, 'sizes' => 1024.0, // 1GB（无实际文件时按 DB 估算回收）
        ]);
        $this->assertTrue(FileService::updateFileMeta($uid, Crypto::encodeId($fid), 'renamed.bin', '')['success']);
        $this->assertFalse(FileService::updateFileMeta($uid, Crypto::encodeId($fid), '../evil', '')['success']);
        $row = $fileRepo->findOwned($uid, $fid);
        $this->assertSame('renamed.bin', $row['names']);
        $this->assertSame('null', $row['pwd']);

        $moveSelf = FileService::updateFileLocate($uid, 'fo', $rootId, $childId, '');
        $this->assertFalse($moveSelf['success']);
        $moveFile = FileService::updateFileLocate($uid, 'fi', Crypto::encodeId($fid), $rootId, '');
        $this->assertTrue($moveFile['success']);
        $this->assertSame($rootId, $fileRepo->findOwned($uid, $fid)['isdic']);

        // P3 F-07：删除改为软删除进入回收站，容量在彻底删除时释放
        $del = FileService::deleteDirectory($uid, $rootId);
        $this->assertTrue($del['success']);
        $this->assertNull($fileRepo->findById($fid));
        $this->assertNull($dirRepo->findOwned($uid, $rootId));
        $this->assertNotNull($fileRepo->findOwnedIncludingDeleted($uid, $fid)['deleted_at']);
        $this->assertEqualsWithDelta(1.0, (float)(new UserRepository())->findById($uid)['capacityed'], 0.001);

        // 恢复：目录与子树恢复后重新可见
        $restore = \App\Services\RecycleBinService::restore($uid, [], [$rootId]);
        $this->assertTrue($restore['success'], json_encode($restore, JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($fileRepo->findById($fid));
        $this->assertNotNull($dirRepo->findOwned($uid, $rootId));
        $this->assertNull($fileRepo->findById($fid)['deleted_at'] ?? null);

        // 再次软删除并彻底删除：释放容量与数据行
        $this->assertTrue(FileService::deleteDirectory($uid, $rootId)['success']);
        $purge = \App\Services\RecycleBinService::purge($uid, [], [$rootId]);
        $this->assertTrue($purge['success'], json_encode($purge, JSON_UNESCAPED_UNICODE));
        $this->assertNull($fileRepo->findOwnedIncludingDeleted($uid, $fid));
        $this->assertNull($dirRepo->findOwnedIncludingDeleted($uid, $rootId));
        $this->assertLessThan(0.001, abs((float)(new UserRepository())->findById($uid)['capacityed']));

        // 单文件软删除 → 彻底删除：预置 0.5GB 已用，彻底删除后归零
        (new UserRepository())->updateProfileField($uid, 'capacityed', 0.5, ['capacityed']);
        $fid2 = 'TG' . strtoupper(bin2hex(random_bytes(4)));
        $this->fileIds[] = $fid2;
        $fileRepo->insert([
            'id' => $fid2, 'names' => 'half.bin', 'pwd' => 'null', 'froms' => $uid,
            'timei' => date('Y-m-d H:i:s'), 'asets' => $uid . '/' . $fid2 . '_half.bin',
            'numd' => -1, 'isdic' => '/', 'sizes' => 512.0,
        ]);
        $this->assertTrue(FileService::deleteFile($uid, Crypto::encodeId($fid2))['success']);
        $this->assertNotNull($fileRepo->findOwnedIncludingDeleted($uid, $fid2));
        $this->assertEqualsWithDelta(0.5, (float)(new UserRepository())->findById($uid)['capacityed'], 0.001);
        $purge2 = \App\Services\RecycleBinService::purge($uid, [Crypto::encodeId($fid2)], []);
        $this->assertTrue($purge2['success']);
        $this->assertLessThan(0.001, abs((float)(new UserRepository())->findById($uid)['capacityed']));

        // 标签规范化与卷宗图标校验（F-10）
        $fid3 = 'TH' . strtoupper(bin2hex(random_bytes(4)));
        $this->fileIds[] = $fid3;
        $fileRepo->insert([
            'id' => $fid3, 'names' => 'tagged.txt', 'pwd' => 'null', 'froms' => $uid,
            'timei' => date('Y-m-d H:i:s'), 'asets' => $uid . '/' . $fid3 . '_tagged.txt',
            'numd' => -1, 'isdic' => '/', 'sizes' => 0.1, 'tags' => '年度,合同',
        ]);
        $this->assertSame('年度,合同', FileService::normalizeTags(' 年度，合同 #年度 ')['tags']);
        $this->assertFalse(FileService::normalizeTags('bad<script>')['ok']);
        $this->assertTrue(FileService::updateFileTags($uid, Crypto::encodeId($fid3), '待归档, 年度')['success']);
        $this->assertSame('待归档,年度', $fileRepo->findOwned($uid, $fid3)['tags']);
        $iconDir = FileService::createDirectory($uid, '图标卷宗', '/', '◆');
        $this->assertTrue($iconDir['success']);
        $iconDirId = (string)$iconDir['message'];
        $this->dirIds[] = $iconDirId;
        $this->assertSame('◆', $dirRepo->findOwned($uid, $iconDirId)['icon']);
        $this->assertTrue(FileService::renameDirectory($uid, $iconDirId, '图标卷宗2', '✦')['success']);
        $this->assertSame('✦', $dirRepo->findOwned($uid, $iconDirId)['icon']);
        $this->assertFalse(FileService::renameDirectory($uid, $iconDirId, '图标卷宗2', '<script>')['success']);
    }

    public function testReportServiceValidationAndCreate(): void
    {
        $uid = $this->makeUser();
        $bad = ReportService::create($uid, Crypto::encodeId('F1'), Crypto::encodeId($uid), 'x.txt', '太短');
        $this->assertFalse($bad['success']);
        $ok = ReportService::create($uid, Crypto::encodeId('F1'), Crypto::encodeId($uid), 'x.txt', '内容涉及侵权需要核查');
        $this->assertTrue($ok['success']);
        $rows = (new ReportRepository())->listAll();
        $found = false;
        foreach ($rows as $row) {
            if ($row['userid'] === $uid && $row['fileid'] === 'F1') {
                $found = true;
                $this->assertSame($uid, $row['beuserid']);
                $this->assertTrue((new ReportRepository())->delete($row['id']));
            }
        }
        $this->assertTrue($found);
    }

    public function testCdkRedeemIsTransactionalAndIdempotent(): void
    {
        $uid = $this->makeUser(10.0, 0.0, '2026-01-01 00:00:00');
        $code = 'TESTCDK' . strtoupper(bin2hex(random_bytes(4)));
        $this->cdkCodes[] = $code;
        (new CdkRepository())->insert($code, 0, 1, 2, '测试会员');
        $res = CdkService::redeem($uid, $code);
        $this->assertTrue($res['success']);
        $this->assertSame('测试会员', $res['words']);
        $row = (new UserRepository())->findById($uid);
        $vipTs = strtotime($row['vip']);
        $this->assertGreaterThan(time() + 7100, $vipTs);
        $this->assertLessThanOrEqual(time() + 7300, $vipTs);
        $this->assertSame(1, (int)(new CdkRepository())->findByCode($code)['used']);
        $second = CdkService::redeem($uid, $code);
        $this->assertFalse($second['success']);
        $this->assertStringContainsString('used', $second['message']);
    }

    public function testPaymentFulfillIsIdempotentAndValidatesAmount(): void
    {
        $orderNo = 'P2TEST' . strtoupper(bin2hex(random_bytes(5)));
        $this->orderNos[] = $orderNo;
        $this->cdkCodes[] = $orderNo . '_vip_month';

        $first = PaymentService::fulfill($orderNo, 'vip_month', 'contact-x', 25.00, 'ACT1');
        $this->assertTrue($first['ok']);
        $this->assertSame($orderNo . '_vip_month', $first['cdk']);
        $second = PaymentService::fulfill($orderNo, 'vip_month', 'contact-x', 25.00);
        $this->assertTrue($second['ok']);
        $this->assertSame('already fulfilled', $second['msg']);
        $this->assertSame($first['cdk'], $second['cdk']);

        $order = (new OrderRepository())->findByNo($orderNo);
        $this->assertSame('paid', $order['status']);
        $this->assertEquals(25.00, (float)$order['amount']);
        $this->assertNotNull($order['paid_at']);
        $this->assertSame(1, (int)(new CdkRepository())->findByCode($first['cdk'])['canuse']);

        $badNo = $orderNo . 'BAD';
        $this->orderNos[] = $badNo;
        $bad = PaymentService::fulfill($badNo, 'vip_month', 'c', 0.01);
        $this->assertFalse($bad['ok']);
        $this->assertSame('amount mismatch', $bad['msg']);
        $this->assertNull((new OrderRepository())->findByNo($badNo));
        $unknown = PaymentService::fulfill($orderNo . 'X', 'nope', 'c', 25);
        $this->assertFalse($unknown['ok']);
    }

    public function testAuditServiceWritesAndSearches(): void
    {
        $action = 'test_audit_' . bin2hex(random_bytes(4));
        $this->auditActions[] = $action;
        AuditService::record($action, 'unit', 'T1', 'ACTOR1', 'hello');
        $rows = AuditService::search(['action' => $action]);
        $this->assertCount(1, $rows);
        $this->assertSame('ACTOR1', $rows[0]['actor_id']);
        $this->assertSame('T1', $rows[0]['target_id']);
        $this->assertSame('hello', $rows[0]['detail']);
        $this->assertSame(1, AuditService::count(['action' => $action]));
    }

    public function testShareSpaceConfigAndShareRepository(): void
    {
        $uid = $this->makeUser();
        $alists = json_encode([
            '我的档案局', '交付清单', 'code-123', '/ast/photo/background1.jpeg', 'null',
            "标题一||内容一\n标题二||内容二",
        ], JSON_UNESCAPED_UNICODE);
        $save = ShareService::saveFromConsole($uid, $alists);
        $this->assertTrue($save['success']);
        $cfg = ShareService::readConfig($uid);
        $this->assertSame('我的档案局', $cfg['raw']['head']);
        $this->assertSame('code-123', $cfg['raw']['password']);
        $this->assertCount(2, $cfg['notice']);
        $this->assertSame('内容二', $cfg['notice'][1][1]);

        $data = ShareService::sharePageData(Crypto::encodeId($uid));
        $this->assertNotNull($data);
        $this->assertSame('我的档案局', $data['head']);
        $this->assertTrue(ShareService::requiresPassword($data));
        $_SESSION = [];
        $wrong = ShareService::verifyPassword('tok-' . $uid, 'bad', $data);
        $this->assertFalse($wrong['ok']);
        $right = ShareService::verifyPassword('tok-' . $uid, 'code-123', $data);
        $this->assertTrue($right['ok']);
        $this->assertTrue(ShareService::isUnlocked('tok-' . $uid, $data));
        $badAssets = ShareService::saveFromConsole($uid, json_encode(['h', 't', '', 'javascript:alert(1)', '', '']));
        $this->assertFalse($badAssets['success']);

        $repo = new ShareRepository();
        $token = 'sharetest' . bin2hex(random_bytes(5));
        $this->shareTokens[] = $token;
        $id = $repo->create([
            'user_id' => $uid, 'resource_type' => 'file', 'resource_id' => 'F1',
            'token' => $token, 'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        $row = $repo->findByToken($token);
        $this->assertSame($id, (int)$row['id']);
        $this->assertTrue($repo->revoke($uid, $id));
        $this->assertNotNull($repo->findByToken($token)['revoked_at']);

        $_SERVER['HTTPS'] = 'off';
        $_SERVER['HTTP_HOST'] = 'example.test';
        $url = ShareService::spaceUrl($uid);
        $this->assertStringStartsWith('http://example.test/share/', $url);
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_HOST']);
    }

    public function testQuotaReservationLocking(): void
    {
        // 容量 0.000001 GB ≈ 1073 字节
        $uid = $this->makeUser(0.000001, 0.0);
        $this->assertTrue(QuotaService::reserveUpload($uid, 'up1', 900));
        $this->assertTrue(QuotaService::reserveUpload($uid, 'up1', 900)); // 同会话幂等
        $this->assertFalse(QuotaService::reserveUpload($uid, 'up2', 900)); // 叠加超限
        $this->assertGreaterThanOrEqual(900, QuotaService::reservedBytes($uid));
        QuotaService::releaseUpload($uid, 'up1');
        $this->assertSame(0, QuotaService::reservedBytes($uid));
        $this->assertTrue(QuotaService::reserveUpload($uid, 'up2', 900));
        QuotaService::releaseUpload($uid, 'up2');
    }

    public function testPaymentNotifySignatureAndReplay(): void
    {
        $cfg = PaymentService::epayConfig();
        $orderNo = 'P2NOTIFY' . strtoupper(bin2hex(random_bytes(5)));
        $this->orderNos[] = $orderNo;
        $this->cdkCodes[] = $orderNo . '_vip_month';
        $param = urlencode('contact|vip_month|/console/vips.php|w');
        $params = [
            'pid' => $cfg['pid'],
            'trade_no' => 'T' . bin2hex(random_bytes(3)),
            'out_trade_no' => $orderNo,
            'type' => 'alipay',
            'name' => 'vip_month',
            'money' => '25.00',
            'trade_status' => 'TRADE_SUCCESS',
            'param' => $param,
        ];
        $sign = static function (array $p, string $key): string {
            $filtered = [];
            foreach ($p as $k => $v) {
                if ($k !== 'sign' && $k !== 'sign_type' && $v !== '' && $v !== null) {
                    $filtered[$k] = $v;
                }
            }
            ksort($filtered);
            $s = '';
            foreach ($filtered as $k => $v) {
                $s .= $k . '=' . $v . '&';
            }
            return md5(substr($s, 0, -1) . $key);
        };
        $params['sign'] = $sign($params, $cfg['key']);
        $params['sign_type'] = 'MD5';

        $first = PaymentService::handleNotify($params);
        $this->assertTrue($first['ok'], json_encode($first, JSON_UNESCAPED_UNICODE));
        $order = (new OrderRepository())->findByNo($orderNo);
        $this->assertSame('paid', $order['status']);
        $this->assertSame($orderNo . '_vip_month', $order['callway']);

        $replay = PaymentService::handleNotify($params);
        $this->assertTrue($replay['ok']);
        $this->assertSame('already fulfilled', $replay['msg']);
        $this->assertNotNull((new CdkRepository())->findByCode($orderNo . '_vip_month'));

        $badSign = $params;
        $badSign['sign'] = 'deadbeef';
        $bad = PaymentService::handleNotify($badSign);
        $this->assertFalse($bad['ok']);
        $this->assertSame('verify failed', $bad['msg']);

        $badAmount = $params;
        $badAmount['money'] = '1.00';
        $badAmount['sign'] = $sign($badAmount, $cfg['key']);
        $amount = PaymentService::handleNotify($badAmount);
        $this->assertFalse($amount['ok']);

        $ret = PaymentService::handleReturn([
            'out_trade_no' => $orderNo,
            'trade_status' => 'TRADE_SUCCESS',
            'param' => $param,
            'sign' => 'bad-sign',
        ]);
        $this->assertFalse($ret['ok']);
        $this->assertStringContainsString('支付未完成或签名校验失败', $ret['message']);
    }

    public function testPaymentReconcileDegradesGracefully(): void
    {
        $orderNo = 'P2PEND' . strtoupper(bin2hex(random_bytes(5)));
        $this->orderNos[] = $orderNo;
        (new OrderRepository())->insertPending($orderNo, 'vip_month', 25.00, 'contact');
        $local = PaymentService::reconcile($orderNo, false);
        $this->assertFalse($local['fulfilled']);
        $this->assertSame('pending', $local['status']);
        $remote = PaymentService::reconcile($orderNo, true);
        $this->assertFalse($remote['fulfilled']);
        $this->assertContains($remote['status'], ['degraded', 'pending', 'unknown']);
        $this->assertNotSame('', $remote['message']);
        $this->assertSame('pending', (new OrderRepository())->findByNo($orderNo)['status']);
    }

    public function testMailServiceRejectsInvalidRequests(): void
    {
        $res = MailService::sendRegistrationMail('a@example.com', 'anything', 'x');
        $this->assertSame(400, $res['code']);
        $res2 = MailService::sendRegistrationMail('not-an-email', 'codetoregister', 'codetoregister:a@example.com');
        $this->assertSame(400, $res2['code']);
        // 合法格式但未配置 SMTP 时也应走发送失败分支而不是注入其它主题
        $this->assertSame('invalid mail request', $res2['message']);
    }
}

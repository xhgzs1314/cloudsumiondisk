<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Jobs\BuildZipJob;
use App\Jobs\CleanupTrashJob;
use App\Jobs\Queue;
use App\Jobs\Worker;
use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\OrderRepository;
use App\Repositories\ShareRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\EmailCodeService;
use App\Services\ExportService;
use App\Services\FileService;
use App\Services\PaymentService;
use App\Services\PreviewService;
use App\Services\QuotaService;
use App\Services\RecycleBinService;
use App\Services\SearchService;
use App\Services\ShareService;
use App\Services\WebDavService;
use App\Storage\StorageManager;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Password;
use App\Support\RedisClient;
use App\Support\Session;
use PHPUnit\Framework\TestCase;

/**
 * P3 功能补齐集成测试（F-01/F-03/F-04/F-05/F-06/F-07/F-08/F-09/F-11）
 * 依赖开发库 + Redis；每个用例自建数据并在 tearDown 清理。
 */
final class P3IntegrationTest extends TestCase
{
    private \PDO $pdo;
    /** @var array<int,string> */
    private array $userIds = [];
    /** @var array<int,string> */
    private array $fileIds = [];
    /** @var array<int,string> */
    private array $dirIds = [];
    /** @var array<int,string> */
    private array $shareTokens = [];
    /** @var array<int,string> */
    private array $orderNos = [];
    /** @var array<int,string> */
    private array $exportIds = [];

    protected function setUp(): void
    {
        $this->pdo = Database::pdo();
    }

    protected function tearDown(): void
    {
        $pdo = $this->pdo;
        $in = static fn (array $v): string => implode(',', array_fill(0, max(1, count($v)), '?'));
        $run = static function (string $sql, array $params) use ($pdo): void {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        };
        if ($this->fileIds) {
            $run('DELETE FROM `files` WHERE `id` IN (' . $in($this->fileIds) . ')', $this->fileIds);
        }
        if ($this->dirIds) {
            $run('DELETE FROM `dic` WHERE `id` IN (' . $in($this->dirIds) . ')', $this->dirIds);
        }
        if ($this->userIds) {
            $run('DELETE FROM `files` WHERE `froms` IN (' . $in($this->userIds) . ')', $this->userIds);
            $run('DELETE FROM `dic` WHERE `froms` IN (' . $in($this->userIds) . ')', $this->userIds);
            $run('DELETE i FROM `share_link_items` i JOIN `shares` s ON s.id = i.share_id WHERE s.user_id IN (' . $in($this->userIds) . ')', $this->userIds);
            $run('DELETE FROM `shares` WHERE `user_id` IN (' . $in($this->userIds) . ')', $this->userIds);
            $run('DELETE FROM `share_spaces` WHERE `user_id` IN (' . $in($this->userIds) . ')', $this->userIds);
            $run('DELETE FROM `orders` WHERE `user_id` IN (' . $in($this->userIds) . ')', $this->userIds);
            $run('DELETE FROM `audit_log` WHERE `actor_id` IN (' . $in($this->userIds) . ')', $this->userIds);
            $run('DELETE FROM `user` WHERE `id` IN (' . $in($this->userIds) . ')', $this->userIds);
            foreach ($this->userIds as $uid) {
                try {
                    $redis = RedisClient::connection();
                    $redis->del('csd:user:tokens:' . $uid);
                    $redis->del('csd:quota:reserved:' . $uid);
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
        if ($this->shareTokens) {
            $run('DELETE i FROM `share_link_items` i JOIN `shares` s ON s.id = i.share_id WHERE s.token IN (' . $in($this->shareTokens) . ')', $this->shareTokens);
            $run('DELETE FROM `shares` WHERE `token` IN (' . $in($this->shareTokens) . ')', $this->shareTokens);
        }
        if ($this->orderNos) {
            $run('DELETE FROM `orders` WHERE `orders` IN (' . $in($this->orderNos) . ')', $this->orderNos);
            $cleanCdk = [];
            foreach ($this->orderNos as $no) {
                $cleanCdk[] = $no . '_vip_month';
            }
            $run('DELETE FROM `cdk` WHERE `cdk` IN (' . $in($cleanCdk) . ')', $cleanCdk);
        }
        foreach ($this->exportIds as $id) {
            @unlink(CSD_STORAGE_PATH . '/exports/' . $id . '.zip');
            @unlink(CSD_STORAGE_PATH . '/exports/' . $id . '.zip.tmp');
            try {
                RedisClient::connection()->del('csd:export:' . $id);
            } catch (\Throwable $e) {
            }
        }
        // 清理本测试产生的无 actor 审计行为（仅 P3 专用动作）
        $actions = [
            'email_code_issue', 'email_code_verify', 'password_reset', 'share_link_create',
            'share_link_revoke', 'share_link_password_failed', 'export_request', 'export_ready',
            'export_download', 'dav_auth', 'daily_checkin', 'trash_restore', 'trash_purge',
            'batch_move', 'batch_delete', 'test_p3_audit',
        ];
        $run('DELETE FROM `audit_log` WHERE `action` IN (' . $in($actions) . ')', $actions);
        $_SESSION = [];
    }

    private function makeUser(float $capacity = 10.0, float $capacityed = 0.0, float $rate = 10.0, float $rated = 0.0, string $qddate = '1970-01-01 00:00:00'): string
    {
        $uid = 'P3' . strtoupper(bin2hex(random_bytes(5)));
        $this->userIds[] = $uid;
        (new UserRepository())->create([
            'id' => $uid,
            'username' => 'p3_' . strtolower($uid),
            'password' => Password::hash('secret123'),
            'bdmail' => strtolower($uid) . '@example.com',
            'capacity' => $capacity,
            'rate' => $rate,
            'rated' => $rated,
            'capacityed' => $capacityed,
            'vip' => '1970-01-01 00:00:00',
            'qddate' => $qddate,
        ]);
        return $uid;
    }

    /**
     * @return array<string,mixed>
     */
    private function makeFile(string $uid, string $name, string $dir = '/', ?string $content = null, string $tags = '', ?string $timei = null, ?float $sizes = null): array
    {
        $repo = new FileRepository();
        do {
            $fid = 'F3' . strtoupper(bin2hex(random_bytes(4)));
        } while ($repo->idExists($fid));
        $this->fileIds[] = $fid;
        $key = $uid . '/' . $fid . '_' . $name;
        if ($content !== null) {
            StorageManager::local()->putRange($key, 0, $content);
        }
        $sizeMb = $sizes ?? ($content !== null ? strlen($content) / (1024 * 1024) : 0.5);
        $row = [
            'id' => $fid,
            'names' => $name,
            'pwd' => 'null',
            'froms' => $uid,
            'timei' => $timei ?? date('Y-m-d H:i:s'),
            'asets' => $key,
            'numd' => -1,
            'isdic' => $dir,
            'sizes' => $sizeMb,
            'tags' => $tags,
        ];
        $repo->insert($row);
        return $repo->findById($fid) ?? $row;
    }

    private function makeDir(string $uid, string $name, string $parent = '/', string $icon = ''): string
    {
        $res = FileService::createDirectory($uid, $name, $parent, $icon);
        $this->assertTrue($res['success'], json_encode($res, JSON_UNESCAPED_UNICODE));
        $id = (string)$res['message'];
        $this->dirIds[] = $id;
        return $id;
    }

    private function fakeIp(): string
    {
        return '10.99.' . random_int(1, 250) . '.' . random_int(1, 250);
    }

    private function emailCodeKey(string $purpose, string $email): string
    {
        return 'csd:emailcode:' . $purpose . ':' . hash('sha256', strtolower($email));
    }

    public function testEmailCodeIssueVerifyAndSingleUse(): void
    {
        $email = 'p3code_' . bin2hex(random_bytes(4)) . '@example.com';
        try {
            $issue = EmailCodeService::issue('register', $email, $this->fakeIp());
            $this->assertTrue($issue['ok'], json_encode($issue, JSON_UNESCAPED_UNICODE));
            $this->assertMatchesRegularExpression('/^\d{6}$/', (string)($issue['debug_code'] ?? ''));
            $code = (string)$issue['debug_code'];
            $wrong = $code === '000000' ? '111111' : '000000';
            $bad = EmailCodeService::verify('register', $email, $wrong, $this->fakeIp());
            $this->assertFalse($bad['ok']);
            $ok = EmailCodeService::verify('register', $email, $code, $this->fakeIp());
            $this->assertTrue($ok['ok'], json_encode($ok, JSON_UNESCAPED_UNICODE));
            $reuse = EmailCodeService::verify('register', $email, $code, $this->fakeIp());
            $this->assertFalse($reuse['ok']);

            $badEmail = EmailCodeService::issue('register', 'not-an-email', $this->fakeIp());
            $this->assertFalse($badEmail['ok']);
            $badPurpose = EmailCodeService::issue('other', $email, $this->fakeIp());
            $this->assertFalse($badPurpose['ok']);
            $unknownReset = EmailCodeService::issue('reset', 'nobody_' . bin2hex(random_bytes(3)) . '@example.com', $this->fakeIp());
            $this->assertTrue($unknownReset['ok']);
            $this->assertArrayNotHasKey('debug_code', $unknownReset);
        } finally {
            try {
                RedisClient::connection()->del($this->emailCodeKey('register', $email));
            } catch (\Throwable $e) {
            }
        }
    }

    public function testRegisterResetPasswordAndSessionEpoch(): void
    {
        $suffix = strtolower(bin2hex(random_bytes(3)));
        $username = 'p3u' . $suffix;
        $email = 'p3u_' . $suffix . '@example.com';
        $ip = $this->fakeIp();
        try {
            $issue = EmailCodeService::issue('register', $email, $ip);
            $this->assertTrue($issue['ok']);
            $reg = AuthService::register($username, 'secret123', $email, $ip, (string)$issue['debug_code']);
            $this->assertTrue($reg['ok'], json_encode($reg, JSON_UNESCAPED_UNICODE));
            $repo = new UserRepository();
            $row = $repo->findByUsername($username);
            $this->assertNotNull($row);
            $uid = (string)$row['id'];
            $this->userIds[] = $uid;
            $this->assertNotSame('secret123', $row['password']);
            $this->assertTrue(Password::verify('secret123', (string)$row['password']));
            $this->assertNotEmpty($row['mail_verified_at']);

            // 缺少/错误验证码必须被拒绝
            $dupName = AuthService::register($username, 'secret123', 'other_' . $suffix . '@example.com', $ip, '000000');
            $this->assertFalse($dupName['ok']);
            $newEmail = 'p3n_' . $suffix . '@example.com';
            $noCode = AuthService::register('p3n' . $suffix, 'secret123', $newEmail, $ip, '');
            $this->assertFalse($noCode['ok']);
            $this->assertStringContainsString('验证码', (string)$noCode['message']);

            $token = AuthService::issueToken($uid);
            $this->assertSame($uid, AuthService::apiUid($token));

            // 找回密码：重置后旧 token 与旧会话立即失效
            $resetIssue = EmailCodeService::issue('reset', $email, $ip);
            $this->assertTrue($resetIssue['ok']);
            $reset = AuthService::resetPasswordByEmail($email, (string)$resetIssue['debug_code'], 'newpass456', $ip);
            $this->assertTrue($reset['ok'], json_encode($reset, JSON_UNESCAPED_UNICODE));
            $this->assertNull(AuthService::apiUid($token));
            $this->assertFalse(AuthService::login($username, 'secret123', $ip)['ok']);
            $rowAfter = $repo->findById($uid);
            $this->assertSame(1, (int)$rowAfter['session_epoch']);

            // 新密码登录成功，会话携带新纪元
            $login = AuthService::login($username, 'newpass456', $ip);
            $this->assertTrue($login['ok'], json_encode($login, JSON_UNESCAPED_UNICODE));
            Session::start();
            $this->assertSame($uid, Session::consoleUid());
            $token2 = AuthService::issueToken($uid);

            // 改密：旧 token 撤销 + 旧会话 epoch 失配
            $change = AuthService::userChangePassword($uid, 'newpass456', 'thirdpass789');
            $this->assertTrue($change['ok'], json_encode($change, JSON_UNESCAPED_UNICODE));
            $this->assertNull(AuthService::apiUid($token2));
            $this->assertNull(Session::consoleUid());
            $this->assertSame(2, (int)$repo->findById($uid)['session_epoch']);
            $this->assertFalse(AuthService::userChangePassword($uid, 'newpass456', 'another123')['ok']);
            $this->assertFalse(AuthService::userChangePassword($uid, 'thirdpass789', '123')['ok']);
            Session::logoutConsole();
        } finally {
            try {
                RedisClient::connection()->del($this->emailCodeKey('register', $email), $this->emailCodeKey('reset', $email));
            } catch (\Throwable $e) {
            }
        }
    }

    public function testShareLinkExpiryPasswordPermissionRevoke(): void
    {
        $uid = $this->makeUser(10.0, 0.0, 10.0, 0.0);
        $other = $this->makeUser();
        $dirId = $this->makeDir($uid, '共享卷宗');
        $fileInDir = $this->makeFile($uid, 'inside.txt', $dirId, 'hello share', '', null, 0.001);
        $rootFile = $this->makeFile($uid, 'root.txt', '/', 'root content', '', null, 0.001);

        $create = ShareService::createLink($uid, 'file', (string)$fileInDir['id'], [
            'expires_in' => 1, 'password' => 'pass1234', 'permission' => 'download',
        ]);
        $this->assertTrue($create['ok'], json_encode($create, JSON_UNESCAPED_UNICODE));
        $token = (string)$create['token'];
        $this->shareTokens[] = $token;
        $resolved = ShareService::resolveLink($token);
        $this->assertSame('active', $resolved['state']);
        $this->assertTrue(ShareService::linkRequiresPassword($resolved['row']));
        $this->assertFalse(ShareService::isLinkUnlocked($token, $resolved['row']));
        $_SESSION = [];
        $this->assertFalse(ShareService::verifyLinkPassword($token, 'wrong', $resolved['row'])['ok']);
        $this->assertTrue(ShareService::verifyLinkPassword($token, 'pass1234', $resolved['row'])['ok']);
        $this->assertTrue(ShareService::isLinkUnlocked($token, $resolved['row']));
        $this->assertTrue(ShareService::linkAllowsFile($resolved['row'], $fileInDir));
        $this->assertFalse(ShareService::linkAllowsFile($resolved['row'], $rootFile));

        $download = FileService::prepareLinkDownload($resolved['row'], $fileInDir, $uid);
        $this->assertTrue($download['ok'], json_encode($download, JSON_UNESCAPED_UNICODE));
        $this->assertSame(strlen('hello share'), $download['size']);

        // 目录链接：后代可访问、view 权限禁止下载
        $dirLink = ShareService::createLink($uid, 'dir', $dirId, [
            'expires_in' => 7, 'permission' => 'view',
        ]);
        $this->assertTrue($dirLink['ok']);
        $dirToken = (string)$dirLink['token'];
        $this->shareTokens[] = $dirToken;
        $dirResolved = ShareService::resolveLink($dirToken);
        $this->assertSame('active', $dirResolved['state']);
        $this->assertFalse(ShareService::linkRequiresPassword($dirResolved['row']));
        $this->assertTrue(ShareService::isLinkUnlocked($dirToken, $dirResolved['row']));
        $this->assertTrue(ShareService::linkAllowsFile($dirResolved['row'], $fileInDir));
        $this->assertFalse(ShareService::linkAllowsFile($dirResolved['row'], $rootFile));
        $listing = ShareService::linkListing($dirResolved['row']);
        $this->assertSame($dirId, $listing['current']);
        $this->assertCount(1, $listing['files']);
        $listingBack = ShareService::linkListing($dirResolved['row'], $other);
        $this->assertSame($dirId, $listingBack['current']);
        $blocked = FileService::prepareLinkDownload($dirResolved['row'], $fileInDir, $uid);
        $this->assertFalse($blocked['ok']);
        $this->assertSame(403, $blocked['status']);

        // 过期与撤销状态
        $expiredCreate = ShareService::createLink($uid, 'file', (string)$rootFile['id'], ['expires_in' => 1]);
        $expiredToken = (string)$expiredCreate['token'];
        $this->shareTokens[] = $expiredToken;
        $this->pdo->prepare('UPDATE `shares` SET `expires_at` = ? WHERE `token` = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), $expiredToken]);
        $this->assertSame('expired', ShareService::resolveLink($expiredToken)['state']);

        $revoke = ShareService::revokeLink($uid, (int)$create['id']);
        $this->assertTrue($revoke['ok']);
        $this->assertSame('revoked', ShareService::resolveLink($token)['state']);
        $this->assertFalse(ShareService::revokeLink($other, (int)$dirLink['id'])['ok']);
        $this->assertFalse(ShareService::createLink($other, 'file', (string)$rootFile['id'])['ok']);
        $this->assertFalse(ShareService::createLink($uid, 'file', (string)$rootFile['id'], ['password' => '12'])['ok']);
        $this->assertFalse(ShareService::createLink($uid, 'file', (string)$rootFile['id'], ['expires_in' => 999])['ok']);

        $links = ShareService::listLinks($uid);
        $this->assertNotEmpty($links);
        $statuses = array_column($links, 'status');
        $this->assertContains('active', $statuses);
        $this->assertContains('revoked', $statuses);
        $this->assertContains('expired', $statuses);
    }

    public function testSearchFiltersTagAndPagination(): void
    {
        $uid = $this->makeUser();
        $dirId = $this->makeDir($uid, '检索目录');
        $this->makeFile($uid, '年度报告.pdf', '/', null, '年度,合同', '2026-11-01 10:00:00', 12.5);
        $this->makeFile($uid, '海边.JPG', '/', null, '照片', '2026-12-01 10:00:00', 3.2);
        $this->makeFile($uid, '备份.zip', '/', null, '', '2026-12-15 10:00:00', 800.0);
        $this->makeFile($uid, 'notes.txt', $dirId, null, '合同', '2026-12-10 10:00:00', 0.01);
        $deleted = $this->makeFile($uid, 'gone.pdf', '/', null, '年度', '2026-12-12 10:00:00', 1.0);
        $this->pdo->prepare('UPDATE `files` SET `deleted_at` = NOW() WHERE `id` = ?')->execute([$deleted['id']]);
        for ($i = 1; $i <= 21; $i++) {
            $this->makeFile($uid, 'bulk-' . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . '.txt', '/', null, '批量', '2026-10-01 10:00:00', 0.1);
        }

        $q = SearchService::searchOwned($uid, ['q' => '年度']);
        $this->assertSame(1, $q['total']);
        $this->assertSame('年度报告.pdf', $q['items'][0]['names']);

        $type = SearchService::searchOwned($uid, ['type' => 'image']);
        $this->assertSame(1, $type['total']);
        $this->assertSame('海边.JPG', $type['items'][0]['names']);

        $tag = SearchService::searchOwned($uid, ['tag' => '合同']);
        $this->assertSame(2, $tag['total']);
        $names = array_column($tag['items'], 'names');
        sort($names);
        $this->assertSame(['notes.txt', '年度报告.pdf'], $names);

        $date = SearchService::searchOwned($uid, ['date_from' => '2026-12-01', 'date_to' => '2026-12-31']);
        $this->assertSame(3, $date['total']);

        $size = SearchService::searchOwned($uid, ['size_min' => '5', 'size_max' => '900']);
        $this->assertSame(2, $size['total']);

        $all = SearchService::searchOwned($uid, []);
        $this->assertSame(25, $all['total']);
        $this->assertSame(2, $all['pages']);
        $this->assertSame(1, $all['page']);
        $this->assertCount(20, $all['items']);
        $page2 = SearchService::searchOwned($uid, ['page' => '2']);
        $this->assertSame(2, $page2['page']);
        $this->assertCount(5, $page2['items']);
        $beyond = SearchService::searchOwned($uid, ['page' => '99']);
        $this->assertSame(2, $beyond['page']);
        $this->assertSame(0, SearchService::searchOwned($otherNo = $this->makeUser(), ['q' => '年度'])['total']);
    }

    public function testPreviewModesAuthorizationAndShareAccess(): void
    {
        $uid = $this->makeUser();
        $other = $this->makeUser();
        $text = $this->makeFile($uid, 'readme.txt', '/', 'hello preview text', '', null, 0.001);
        $img = $this->makeFile($uid, 'pic.png', '/', null, '', null, 0.001);
        $source = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($source);
        $png = (string)ob_get_clean();
        imagedestroy($source);
        StorageManager::local()->putRange((string)$img['asets'], 0, $png);
        $this->pdo->prepare('UPDATE `files` SET `sizes` = ? WHERE `id` = ?')->execute([strlen($png) / (1024 * 1024), $img['id']]);
        $video = $this->makeFile($uid, 'clip.mp4', '/', 'fake-video-bytes', '', null, 0.001);
        $unsupported = $this->makeFile($uid, 'archive.zip', '/', 'PK-fake', '', null, 0.001);

        $prepText = PreviewService::prepare(Crypto::encodeId((string)$text['id']), $uid);
        $this->assertTrue($prepText['ok']);
        $this->assertSame('text', $prepText['mode']);
        $this->assertSame('hello preview text', StorageManager::readBytes((string)$text['asets'], 0, 64));

        $this->assertSame('image', PreviewService::prepare(Crypto::encodeId((string)$img['id']), $uid)['mode']);
        $this->assertSame('video', PreviewService::prepare(Crypto::encodeId((string)$video['id']), $uid)['mode']);
        $this->assertSame(415, PreviewService::prepare(Crypto::encodeId((string)$unsupported['id']), $uid)['status']);
        $this->assertSame(403, PreviewService::prepare(Crypto::encodeId((string)$text['id']), $other)['status']);
        $this->assertSame(401, PreviewService::prepare(Crypto::encodeId((string)$text['id']), null)['status']);
        $this->assertSame(404, PreviewService::prepare(Crypto::encodeId('missingid'), $uid)['status']);

        // 分享链接：密码锁定/解锁、范围限制
        $link = ShareService::createLink($uid, 'file', (string)$text['id'], ['expires_in' => 1, 'password' => 'abc123', 'permission' => 'view']);
        $token = (string)$link['token'];
        $this->shareTokens[] = $token;
        $_SESSION = [];
        $this->assertSame(403, PreviewService::prepare(Crypto::encodeId((string)$text['id']), null, $token)['status']);
        $row = ShareService::resolveLink($token)['row'];
        $this->assertTrue(ShareService::verifyLinkPassword($token, 'abc123', $row)['ok']);
        $this->assertTrue(PreviewService::prepare(Crypto::encodeId((string)$text['id']), null, $token)['ok']);
        $this->assertSame(403, PreviewService::prepare(Crypto::encodeId((string)$img['id']), null, $token)['status']);

        // 分享空间凭证
        $spaceToken = Crypto::encodeId($uid);
        $this->assertTrue(PreviewService::prepare(Crypto::encodeId((string)$text['id']), null, '', $spaceToken)['ok']);
        $otherSpace = Crypto::encodeId($other);
        $this->assertSame(403, PreviewService::prepare(Crypto::encodeId((string)$text['id']), null, '', $otherSpace)['status']);
        $_SESSION = [];
    }

    public function testCheckinRewardsTrafficQuotaDirectionAndOncePerDay(): void
    {
        $uid = $this->makeUser(10.0, 0.0, 1.0, 0.25, '2026-01-01 00:00:00');
        $res = QuotaService::dailyCheckin($uid);
        $this->assertTrue($res['success'], json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertGreaterThanOrEqual(100, $res['delta_mb']);
        $this->assertLessThanOrEqual(307, $res['delta_mb']);
        $this->assertStringContainsString('MB', $res['message']);
        $row = (new UserRepository())->findById($uid);
        $this->assertEqualsWithDelta(1.0 + $res['delta_mb'] / 1024, (float)$row['rate'], 0.001);
        $this->assertEqualsWithDelta(0.25, (float)$row['rated'], 0.0001);
        $this->assertSame(date('Y-m-d'), date('Y-m-d', strtotime((string)$row['qddate'])));
        $second = QuotaService::dailyCheckin($uid);
        $this->assertFalse($second['success']);
        $this->assertStringContainsString('已签到', $second['message']);
    }

    public function testSoftDeleteRestorePurgeAndExpiredJob(): void
    {
        $uid = $this->makeUser(10.0, 0.0);
        $file = $this->makeFile($uid, 'trash.txt', '/', str_repeat('a', 1024), '', null, 1024 / (1024 * 1024));
        (new UserRepository())->addCapacityUsed($uid, 1024 / (1024 * 1024 * 1024));
        $this->assertTrue(FileService::deleteFile($uid, Crypto::encodeId((string)$file['id']))['success']);
        $this->assertNull((new FileRepository())->findById((string)$file['id']));
        $list = RecycleBinService::list($uid);
        $this->assertCount(1, $list['files']);
        $this->assertGreaterThanOrEqual(29, $list['files'][0]['days_left']);
        $restore = RecycleBinService::restore($uid, [Crypto::encodeId((string)$file['id'])], []);
        $this->assertTrue($restore['success']);
        $this->assertNotNull((new FileRepository())->findById((string)$file['id']));

        $this->assertTrue(FileService::deleteFile($uid, Crypto::encodeId((string)$file['id']))['success']);
        $this->assertTrue(RecycleBinService::purge($uid, [Crypto::encodeId((string)$file['id'])], [])['success']);
        $this->assertNull((new FileRepository())->findOwnedIncludingDeleted($uid, (string)$file['id']));
        $this->assertFalse(StorageManager::local()->exists((string)$file['asets']));
        $this->assertLessThan(0.001, abs((float)(new UserRepository())->findById($uid)['capacityed']));

        // 过期清理任务：把删除时间拨到 40 天前，再由队列任务清理
        $expired = $this->makeFile($uid, 'expired.txt', '/', 'expired', '', null, 0.001);
        $this->assertTrue(FileService::deleteFile($uid, Crypto::encodeId((string)$expired['id']))['success']);
        $this->pdo->prepare('UPDATE `files` SET `deleted_at` = ? WHERE `id` = ?')
            ->execute([date('Y-m-d H:i:s', time() - 40 * 86400), $expired['id']]);
        $job = new CleanupTrashJob();
        $res = $job->handle(['days' => 30, 'limit' => 100]);
        $this->assertGreaterThanOrEqual(1, $res['purged_files']);
        $this->assertNull((new FileRepository())->findOwnedIncludingDeleted($uid, (string)$expired['id']));
        $this->assertArrayHasKey('exports_removed', $res);
    }

    public function testBatchMoveDeleteAndQueuedZipExport(): void
    {
        $uid = $this->makeUser();
        $target = $this->makeDir($uid, '目标卷宗');
        $f1 = $this->makeFile($uid, 'a.txt', '/', 'alpha', '', null, 0.001);
        $f2 = $this->makeFile($uid, 'b.txt', '/', 'beta', '', null, 0.001);
        $move = FileService::batchMove($uid, [Crypto::encodeId((string)$f1['id'])], [], $target);
        $this->assertTrue($move['success'], json_encode($move, JSON_UNESCAPED_UNICODE));
        $this->assertSame($target, (new FileRepository())->findOwned($uid, (string)$f1['id'])['isdic']);
        $badMove = FileService::batchMove($uid, [Crypto::encodeId((string)$f2['id'])], [], 'missing');
        $this->assertFalse($badMove['success']);

        $del = FileService::batchDelete($uid, [Crypto::encodeId((string)$f1['id'])], []);
        $this->assertTrue($del['success']);
        $this->assertNull((new FileRepository())->findById((string)$f1['id']));
        $restore = RecycleBinService::restore($uid, [Crypto::encodeId((string)$f1['id'])], []);
        $this->assertTrue($restore['success']);
        $this->assertNotNull((new FileRepository())->findById((string)$f1['id']));

        $prefix = 'csd:q:test:' . bin2hex(random_bytes(4)) . ':';
        $queue = new Queue($prefix);
        try {
            $collect = FileService::collectFilesForExport($uid, [Crypto::encodeId((string)$f1['id'])], [$target]);
            $this->assertCount(1, $collect['files']);
            $req = ExportService::requestZip($uid, [Crypto::encodeId((string)$f1['id'])], [], $queue);
            $this->assertTrue($req['success'], json_encode($req, JSON_UNESCAPED_UNICODE));
            $exportId = (string)$req['id'];
            $this->exportIds[] = $exportId;
            $this->assertSame('pending', ExportService::status($uid, $exportId)['status']);
            $worker = new Worker($queue, [BuildZipJob::class => BuildZipJob::class]);
            $run = $worker->runOnce();
            $this->assertSame('done', $run['status'], json_encode($run, JSON_UNESCAPED_UNICODE));
            $status = ExportService::status($uid, $exportId);
            $this->assertSame('ready', $status['status']);
            $this->assertSame(1, $status['file_count']);
            $download = ExportService::download($uid, $exportId);
            $this->assertTrue($download['ok']);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($download['path']) === true);
            $this->assertNotFalse($zip->locateName('a.txt'));
            $zip->close();
            $this->assertFalse(ExportService::download($this->makeUser(), $exportId)['ok']);
            $this->assertSame('forbidden', ExportService::status($this->makeUser(), $exportId)['status']);
        } finally {
            $queue->purge();
        }
    }

    public function testPaymentOrderBoundToBuyerAndPreservedOnFulfill(): void
    {
        $buyer = $this->makeUser();
        $other = $this->makeUser();
        $orderNo = 'P3ORD' . strtoupper(bin2hex(random_bytes(5)));
        $this->orderNos[] = $orderNo;
        (new OrderRepository())->insertPending($orderNo, 'vip_month', 25.00, 'contact-info', $buyer);
        $repo = new OrderRepository();
        $this->assertCount(1, array_filter($repo->listByUser($buyer), static fn (array $o): bool => $o['orders'] === $orderNo));
        $this->assertCount(0, $repo->listByUser($other));
        $this->assertNotNull($repo->findOwnedByNo($orderNo, $buyer));
        $this->assertNull($repo->findOwnedByNo($orderNo, $other));

        $fulfilled = PaymentService::fulfill($orderNo, 'vip_month', 'contact-info', 25.00);
        $this->assertTrue($fulfilled['ok'], json_encode($fulfilled, JSON_UNESCAPED_UNICODE));
        $order = $repo->findByNo($orderNo);
        $this->assertSame('paid', $order['status']);
        $this->assertSame($buyer, $order['user_id']);
        $this->assertCount(1, array_filter($repo->listByUser($buyer), static fn (array $o): bool => $o['orders'] === $orderNo));
    }

    public function testWebDavBasicLifecycleAndSecurity(): void
    {
        $uid = $this->makeUser(10.0, 0.0);
        $username = 'p3_' . strtolower($uid);
        $ip = $this->fakeIp();
        $this->assertFalse(WebDavService::authenticate($username, 'wrong', $ip)['ok']);
        $this->assertTrue(WebDavService::authenticate($username, 'secret123', $ip)['ok']);

        $root = WebDavService::dispatch('PROPFIND', '/dav/', $uid, ['depth' => '1']);
        $this->assertSame(207, $root['status']);
        $this->assertStringContainsString('<D:multistatus', $root['body']);

        $mk = WebDavService::dispatch('MKCOL', '/dav/proj', $uid, []);
        $this->assertSame(201, $mk['status']);
        $dir = (new DirectoryRepository())->findActiveChildByName($uid, '/', 'proj');
        $this->assertNotNull($dir);
        $this->dirIds[] = (string)$dir['id'];

        $put = WebDavService::dispatch('PUT', '/dav/proj/doc.txt', $uid, ['content-length' => '5'], 'hello');
        $this->assertSame(201, $put['status'], $put['body']);
        $file = (new FileRepository())->findActiveByOwnerDirName($uid, (string)$dir['id'], 'doc.txt');
        $this->assertNotNull($file);
        $this->fileIds[] = (string)$file['id'];
        $this->assertSame('hello', StorageManager::readBytes((string)$file['asets'], 0, 10));

        $get = WebDavService::dispatch('GET', '/dav/proj/doc.txt', $uid, []);
        $this->assertSame(200, $get['status']);
        $this->assertSame('5', $get['headers']['Content-Length'] ?? '');
        $this->assertArrayHasKey('stream', $get);

        $overwrite = WebDavService::dispatch('PUT', '/dav/proj/doc.txt', $uid, ['content-length' => '5'], 'world');
        $this->assertSame(204, $overwrite['status']);
        $fileAfter = (new FileRepository())->findActiveByOwnerDirName($uid, (string)$dir['id'], 'doc.txt');
        $this->assertSame('world', StorageManager::readBytes((string)$fileAfter['asets'], 0, 10));
        $this->assertSame(1, (int)(new FileRepository())->countByOwner($uid));

        $pf = WebDavService::dispatch('PROPFIND', '/dav/proj/', $uid, ['depth' => '1']);
        $this->assertSame(207, $pf['status']);
        $this->assertStringContainsString('doc.txt', $pf['body']);

        $rename = WebDavService::dispatch('MOVE', '/dav/proj/doc.txt', $uid, ['destination' => '/dav/proj/moved.txt']);
        $this->assertSame(201, $rename['status']);
        $this->assertNull((new FileRepository())->findActiveByOwnerDirName($uid, (string)$dir['id'], 'doc.txt'));
        $this->assertNotNull((new FileRepository())->findActiveByOwnerDirName($uid, (string)$dir['id'], 'moved.txt'));

        $copy = WebDavService::dispatch('COPY', '/dav/proj/moved.txt', $uid, ['destination' => '/dav/copy.txt']);
        $this->assertSame(201, $copy['status']);
        $copied = (new FileRepository())->findActiveByOwnerDirName($uid, '/', 'copy.txt');
        $this->assertNotNull($copied);
        $this->fileIds[] = (string)$copied['id'];
        $this->assertSame('world', StorageManager::readBytes((string)$copied['asets'], 0, 10));

        // 目录复制
        $copyDir = WebDavService::dispatch('COPY', '/dav/proj', $uid, ['destination' => '/dav/proj-copy']);
        $this->assertSame(201, $copyDir['status'], $copyDir['body']);
        $copiedDir = (new DirectoryRepository())->findActiveChildByName($uid, '/', 'proj-copy');
        $this->assertNotNull($copiedDir);
        $this->dirIds[] = (string)$copiedDir['id'];
        $this->assertNotNull((new FileRepository())->findActiveByOwnerDirName($uid, (string)$copiedDir['id'], 'moved.txt'));
        // 拒绝把目录移动到自身子目录
        $badMove = WebDavService::dispatch('MOVE', '/dav/proj', $uid, ['destination' => '/dav/proj/sub']);
        $this->assertSame(403, $badMove['status']);
        // 删除与不存在
        $del = WebDavService::dispatch('DELETE', '/dav/copy.txt', $uid, []);
        $this->assertSame(204, $del['status']);
        $this->assertSame(404, WebDavService::dispatch('GET', '/dav/copy.txt', $uid, [])['status']);
        // 安全与校验
        $this->assertSame(400, WebDavService::dispatch('GET', '/dav/../secret', $uid, [])['status']);
        $this->assertSame(415, WebDavService::dispatch('PUT', '/dav/evil.php', $uid, ['content-length' => '5'], 'hello')['status']);
        $this->assertSame(415, WebDavService::dispatch('PUT', '/dav/fake.jpg', $uid, ['content-length' => '5'], '<?php')['status']);
        $this->assertSame(409, WebDavService::dispatch('MKCOL', '/dav/missing/child', $uid, [])['status']);
        $this->assertSame(413, WebDavService::dispatch('PUT', '/dav/big.txt', $uid, ['content-length' => (string)(WebDavService::MAX_PUT_BYTES + 1)], 'x')['status']);
    }
}

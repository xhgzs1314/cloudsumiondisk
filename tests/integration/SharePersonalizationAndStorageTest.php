<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\DirectoryRepository;
use App\Repositories\FileRepository;
use App\Repositories\ShareRepository;
use App\Repositories\UserRepository;
use App\Services\FileService;
use App\Services\PreviewService;
use App\Services\SettingsService;
use App\Services\ShareService;
use App\Storage\StorageManager;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Password;
use App\Support\Settings;
use PHPUnit\Framework\TestCase;

/**
 * 分享空间数据库化/个性化、分享链接多对象与更多操作、文件备注/星标、优先存储位置。
 */
final class SharePersonalizationAndStorageTest extends TestCase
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
    private array $auditActions = ['share_config_save', 'share_link_create', 'share_link_update', 'share_link_revoke', 'file_update', 'file_star_update', 'config_storage_save'];
    /** @var array<string,mixed> */
    private array $originalStorage = [];
    /** @var array<string,string|false> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        $this->pdo = Database::pdo();
        $raw = Settings::get('storage_priority', []);
        $this->originalStorage = is_array($raw) ? $raw : [];
        foreach (['CSD_S3_ENDPOINT', 'CSD_S3_BUCKET', 'CSD_S3_ACCESS_KEY', 'CSD_S3_SECRET_KEY', 'CSD_S3_REGION', 'CSD_S3_STRATEGY', 'CSD_S3_FORCE', 'CSD_STORAGE_PRIORITY'] as $name) {
            $this->originalEnv[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        Settings::update('storage_priority', $this->originalStorage);
        Settings::reload();
        foreach ($this->originalEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
            if ($value !== false) {
                $_ENV[$name] = $value;
            } else {
                unset($_ENV[$name]);
            }
        }
        $pdo = $this->pdo;
        $in = static fn (array $v): string => implode(',', array_fill(0, max(1, count($v)), '?'));
        if ($this->fileIds) {
            $stmt = $pdo->prepare('DELETE FROM `files` WHERE `id` IN (' . $in($this->fileIds) . ')');
            $stmt->execute($this->fileIds);
        }
        if ($this->dirIds) {
            $stmt = $pdo->prepare('DELETE FROM `dic` WHERE `id` IN (' . $in($this->dirIds) . ')');
            $stmt->execute($this->dirIds);
        }
        if ($this->shareTokens) {
            $stmt = $pdo->prepare('DELETE i FROM `share_link_items` i JOIN `shares` s ON s.id = i.share_id WHERE s.token IN (' . $in($this->shareTokens) . ')');
            $stmt->execute($this->shareTokens);
            $stmt = $pdo->prepare('DELETE FROM `shares` WHERE `token` IN (' . $in($this->shareTokens) . ')');
            $stmt->execute($this->shareTokens);
        }
        if ($this->userIds) {
            $stmt = $pdo->prepare('DELETE i FROM `share_link_items` i JOIN `shares` s ON s.id = i.share_id WHERE s.user_id IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `shares` WHERE `user_id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `share_spaces` WHERE `user_id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `files` WHERE `froms` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `dic` WHERE `froms` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `user` WHERE `id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            $stmt = $pdo->prepare('DELETE FROM `audit_log` WHERE `actor_id` IN (' . $in($this->userIds) . ')');
            $stmt->execute($this->userIds);
            foreach ($this->userIds as $uid) {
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
        try {
            $stmt = $pdo->prepare('DELETE FROM `audit_log` WHERE `action` IN (' . $in($this->auditActions) . ')');
            $stmt->execute($this->auditActions);
        } catch (\Throwable $e) {
        }
        $_SESSION = [];
    }

    private function makeUser(): string
    {
        $uid = 'SP' . strtoupper(bin2hex(random_bytes(5)));
        $this->userIds[] = $uid;
        (new UserRepository())->create([
            'id' => $uid,
            'username' => 'sp_' . strtolower($uid),
            'password' => Password::hash('secret123'),
            'bdmail' => strtolower($uid) . '@example.com',
            'capacity' => 10.0,
            'rate' => 10.0,
            'rated' => 0.0,
            'capacityed' => 0.0,
            'vip' => '1970-01-01 00:00:00',
            'qddate' => '1970-01-01 00:00:00',
        ]);
        return $uid;
    }

    private function makeFile(string $uid, string $name, string $dir = '/', string $content = 'hello', string $timei = '2026-12-01 10:00:00', float $sizes = 0.001): array
    {
        $repo = new FileRepository();
        do {
            $fid = 'SF' . strtoupper(bin2hex(random_bytes(4)));
        } while ($repo->idExists($fid));
        $this->fileIds[] = $fid;
        $key = $uid . '/' . $fid . '_' . $name;
        StorageManager::local()->putRange($key, 0, $content);
        $repo->insert([
            'id' => $fid, 'names' => $name, 'pwd' => 'null', 'froms' => $uid, 'timei' => $timei,
            'asets' => $key, 'numd' => -1, 'isdic' => $dir, 'sizes' => $sizes, 'tags' => '',
        ]);
        return $repo->findById($fid) ?? [];
    }

    private function makeDir(string $uid, string $name): string
    {
        $res = FileService::createDirectory($uid, $name, '/');
        $this->assertTrue($res['success']);
        $id = (string)$res['message'];
        $this->dirIds[] = $id;
        return $id;
    }

    public function testShareSpaceConfigStoredInDatabaseAndPersonalized(): void
    {
        $uid = $this->makeUser();
        $this->makeFile($uid, 'b.txt', '/', 'bbb', '2026-12-01 10:00:00', 0.002);
        $this->makeFile($uid, 'a.txt', '/', 'aaa', '2026-12-02 10:00:00', 0.005);
        $legacyPath = CSD_STORAGE_PATH . '/uploads/' . $uid . '/drivenormalpz.afikconfig';
        $this->assertFileDoesNotExist($legacyPath);

        $save = ShareService::saveFromConsole($uid, [
            'head' => '我的交付处',
            'title' => '专题卷宗',
            'password' => 'code-2468',
            'password_hint' => '提示：四位数',
            'bkg1' => '/ast/photo/background1.jpeg',
            'bkg2' => 'null',
            'tagline' => '本期交付清单',
            'footer' => '资料室 · 2026',
            'accent' => 'jade',
            'layout' => 'card',
            'sort_by' => 'name',
            'show_meta' => '0',
            'show_notice' => '0',
            'allow_preview' => '0',
            'notice' => "归档说明||请核对编号\n领取方式||联系管理员",
        ]);
        $this->assertTrue($save['success'], $save['message']);
        $this->assertFileDoesNotExist($legacyPath);

        $row = $this->pdo->query("SELECT * FROM `share_spaces` WHERE `user_id` = " . $this->pdo->quote($uid))->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('jade', $row['accent']);
        $this->assertSame('card', $row['layout']);
        $this->assertSame('name', $row['sort_by']);

        $cfg = ShareService::readConfig($uid);
        $this->assertSame('我的交付处', $cfg['raw']['head']);
        $this->assertSame('jade', $cfg['raw']['accent']);
        $this->assertSame('提示：四位数', $cfg['raw']['password_hint']);
        $this->assertCount(2, $cfg['notice']);
        $this->assertStringContainsString('归档说明||请核对编号', $cfg['notice_text']);

        $spaceToken = Crypto::encodeId($uid);
        $data = ShareService::sharePageData($spaceToken);
        $this->assertNotNull($data);
        $this->assertSame('jade', $data['accent']);
        $this->assertSame('card', $data['layout']);
        $this->assertSame('本期交付清单', $data['tagline']);
        $this->assertFalse($data['show_meta']);
        $this->assertFalse($data['show_notice']);
        $this->assertFalse($data['allow_preview']);
        $this->assertSame(['a.txt', 'b.txt'], array_column($data['files'], 'names'));
        $this->assertTrue(ShareService::requiresPassword($data));
        $_SESSION = [];
        $this->assertTrue(ShareService::verifyPassword($spaceToken, 'code-2468', $data)['ok']);
        $this->assertTrue(ShareService::isUnlocked($spaceToken, $data));

        $text = $this->makeFile($uid, 'readme.txt', '/', 'space preview text');
        $preview = PreviewService::prepare(Crypto::encodeId((string)$text['id']), null, '', $spaceToken);
        $this->assertFalse($preview['ok']);
        $this->assertSame(403, $preview['status']);

        $allow = ShareService::saveFromConsole($uid, ['allow_preview' => '1']);
        $this->assertTrue($allow['success']);
        $previewAgain = PreviewService::prepare(Crypto::encodeId((string)$text['id']), null, '', $spaceToken);
        $this->assertTrue($previewAgain['ok'], json_encode($previewAgain, JSON_UNESCAPED_UNICODE));

        $bad = ShareService::saveFromConsole($uid, json_encode(['h', 't', '', 'javascript:alert(1)', '', '']));
        $this->assertFalse($bad['success']);
        $kept = ShareService::readConfig($uid);
        $this->assertSame('我的交付处', $kept['raw']['head']);
    }

    public function testMultiObjectShareLinkAndMoreOperations(): void
    {
        $uid = $this->makeUser();
        $other = $this->makeUser();
        $dirId = $this->makeDir($uid, '资料卷宗');
        $inDir = $this->makeFile($uid, 'inside.txt', $dirId, 'inside');
        $rootFile = $this->makeFile($uid, 'root.txt', '/', 'root');
        $otherFile = $this->makeFile($other, 'other.txt', '/', 'other');

        $created = ShareService::createBundle($uid, [
            ['resource_type' => 'file', 'resource_id' => (string)$inDir['id']],
            ['resource_type' => 'file', 'resource_id' => (string)$rootFile['id']],
            ['resource_type' => 'dir', 'resource_id' => $dirId],
        ], ['expires_in' => 7, 'permission' => 'download', 'audience' => 'public']);
        $this->assertTrue($created['ok'], json_encode($created, JSON_UNESCAPED_UNICODE));
        $this->assertSame(3, $created['items_count']);
        $token = (string)$created['token'];
        $this->shareTokens[] = $token;
        $row = (new ShareRepository())->findByToken($token);
        $this->assertSame('bundle', $row['resource_type']);
        $this->assertSame(3, count((new ShareRepository())->itemsByShareId((int)$row['id'])));

        $resolved = ShareService::resolveLink($token);
        $this->assertSame('active', $resolved['state']);
        $this->assertCount(3, $resolved['items']);
        $this->assertTrue(ShareService::linkAllowsFile($resolved['row'], $inDir));
        $this->assertTrue(ShareService::linkAllowsFile($resolved['row'], $rootFile));
        $this->assertFalse(ShareService::linkAllowsFile($resolved['row'], $otherFile));

        $listing = ShareService::linkListing($resolved['row']);
        $this->assertCount(1, $listing['folders']);
        $this->assertCount(2, $listing['files']);
        $this->assertSame('', $listing['current']);
        $insideListing = ShareService::linkListing($resolved['row'], $dirId);
        $this->assertSame($dirId, $insideListing['current']);
        $this->assertCount(1, $insideListing['files']);
        $blockedDir = FileService::createDirectory($other, '他人卷宗', '/');
        $blockedListing = ShareService::linkListing($resolved['row'], (string)$blockedDir['message']);
        $this->assertSame('', $blockedListing['current']);
        $this->dirIds[] = (string)$blockedDir['message'];

        $preview = PreviewService::prepare(Crypto::encodeId((string)$inDir['id']), null, $token);
        $this->assertTrue($preview['ok'], json_encode($preview, JSON_UNESCAPED_UNICODE));

        $updated = ShareService::updateLink($uid, (int)$row['id'], [
            'audience' => 'login',
            'permission' => 'view',
            'expires_in' => 0,
            'password' => 'linkpass88',
        ]);
        $this->assertTrue($updated['ok'], $updated['message']);
        $after = ShareService::resolveLink($token);
        $rowAfter = $after['row'];
        $this->assertSame('login', ShareService::linkAudience($rowAfter));
        $this->assertSame('view', $rowAfter['permission']);
        $this->assertNull($rowAfter['expires_at']);
        $this->assertTrue(ShareService::linkRequiresPassword($rowAfter));
        $this->assertFalse(ShareService::linkAccessAllowed($rowAfter, null));
        $this->assertTrue(ShareService::linkAccessAllowed($rowAfter, $uid));
        $this->assertFalse(PreviewService::prepare(Crypto::encodeId((string)$rootFile['id']), null, $token)['ok']);
        $previewAnon = PreviewService::prepare(Crypto::encodeId((string)$rootFile['id']), null, $token);
        $this->assertSame(403, $previewAnon['status']);

        $cleared = ShareService::updateLink($uid, (int)$row['id'], ['clear_password' => true, 'expires_in' => 1]);
        $this->assertTrue($cleared['ok']);
        $afterClear = ShareService::resolveLink($token)['row'];
        $this->assertFalse(ShareService::linkRequiresPassword($afterClear));
        $this->assertNotNull($afterClear['expires_at']);

        $notOwned = ShareService::updateLink($other, (int)$row['id'], ['permission' => 'download']);
        $this->assertFalse($notOwned['ok']);
        $bad = ShareService::updateLink($uid, (int)$row['id'], ['audience' => 'nobody']);
        $this->assertFalse($bad['ok']);

        $revoked = ShareService::revokeLink($uid, (int)$row['id']);
        $this->assertTrue($revoked['ok']);
        $afterRevoke = ShareService::updateLink($uid, (int)$row['id'], ['permission' => 'download']);
        $this->assertFalse($afterRevoke['ok']);
    }

    public function testFileRemarkStarAndPrivateDisplay(): void
    {
        $uid = $this->makeUser();
        $file = $this->makeFile($uid, 'note.txt', '/', 'note');
        $encId = Crypto::encodeId((string)$file['id']);
        $res = FileService::updateFileMeta($uid, $encId, 'note-renamed.txt', 'keep-pwd', '标签A,标签B', 0, "重要合同\n请勿外传", 1);
        $this->assertTrue($res['success']);
        $row = (new FileRepository())->findOwned($uid, (string)$file['id']);
        $this->assertSame('note-renamed.txt', $row['names']);
        $this->assertSame('重要合同 请勿外传', $row['remark']);
        $this->assertSame(1, (int)$row['starred']);
        $this->assertSame('keep-pwd', $row['pwd']);

        $list = (new FileRepository())->listByOwnerAndDir($uid, '/');
        $this->assertSame('重要合同 请勿外传', $list[0]['remark']);
        $search = (new FileRepository())->searchOwned($uid, ['q' => 'note-renamed']);
        $this->assertSame('重要合同 请勿外传', $search[0]['remark']);

        $star = FileService::updateFileStarred($uid, $encId, 0);
        $this->assertTrue($star['success']);
        $this->assertSame(0, (int)(new FileRepository())->findOwned($uid, (string)$file['id'])['starred']);
        $this->assertFalse(FileService::updateFileMeta($uid, $encId, 'note-renamed.txt', 'keep-pwd', null, null, str_repeat('长', 201), null)['success']);
        $this->assertSame('', FileService::normalizeRemark("  \r\n "));
    }

    public function testStoragePriorityConfigDrivesUploadTarget(): void
    {
        $default = SettingsService::storage();
        $this->assertContains($default['priority'], ['oss', 'local']);
        Settings::update('storage_priority', []);
        Settings::reload();
        $this->assertSame('oss', SettingsService::storage()['priority']);

        $saved = SettingsService::saveStorage(['priority' => 'local']);
        $this->assertTrue($saved['ok']);
        $this->assertSame('local', SettingsService::storage()['priority']);
        $invalid = SettingsService::saveStorage(['priority' => 'ftp']);
        $this->assertFalse($invalid['ok']);
        $this->assertSame('local', SettingsService::storage()['priority']);

        putenv('CSD_S3_ENDPOINT=https://s3.example.test');
        putenv('CSD_S3_BUCKET=test-bucket');
        putenv('CSD_S3_ACCESS_KEY=test-key');
        putenv('CSD_S3_SECRET_KEY=test-secret');
        putenv('CSD_S3_FORCE');
        putenv('CSD_S3_STRATEGY');
        putenv('CSD_STORAGE_PRIORITY');
        $_ENV['CSD_S3_ENDPOINT'] = 'https://s3.example.test';
        $_ENV['CSD_S3_BUCKET'] = 'test-bucket';
        $_ENV['CSD_S3_ACCESS_KEY'] = 'test-key';
        $_ENV['CSD_S3_SECRET_KEY'] = 'test-secret';

        $this->assertSame('local', StorageManager::forUpload(1024)['name']);
        SettingsService::saveStorage(['priority' => 'oss']);
        $this->assertSame('s3', StorageManager::forUpload(1024)['name']);

        putenv('CSD_STORAGE_PRIORITY=local');
        $this->assertSame('local', StorageManager::forUpload(1024)['name']);
        putenv('CSD_STORAGE_PRIORITY');

        putenv('CSD_S3_BUCKET');
        putenv('CSD_S3_ACCESS_KEY');
        putenv('CSD_S3_SECRET_KEY');
        unset($_ENV['CSD_S3_BUCKET'], $_ENV['CSD_S3_ACCESS_KEY'], $_ENV['CSD_S3_SECRET_KEY']);
        $this->assertSame('local', StorageManager::forUpload(1024)['name']);
    }
}

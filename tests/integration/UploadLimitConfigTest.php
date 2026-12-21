<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Services\SettingsService;
use App\Services\UploadService;
use App\Support\Settings;
use PHPUnit\Framework\TestCase;

/**
 * 后台可配置单文件上传上限（第七轮后追加）：
 * 验证 upload_limit 段读写、边界钳制、上传服务联动与审计，结束后恢复原配置。
 */
final class UploadLimitConfigTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $original = [];

    protected function setUp(): void
    {
        $raw = Settings::get('upload_limit', []);
        $this->original = is_array($raw) ? $raw : [];
    }

    protected function tearDown(): void
    {
        Settings::update('upload_limit', $this->original);
        Settings::reload();
    }

    public function testUploadLimitConfigDrivesUploadService(): void
    {
        $saved = SettingsService::saveUpload(['max_mb' => '150']);
        $this->assertTrue($saved['ok'], (string)$saved['message']);
        $this->assertSame(150, SettingsService::upload()['max_mb']);
        $this->assertSame(150 * 1048576, UploadService::maxUploadBytes());
    }

    public function testUploadLimitRejectsOutOfRangeAndKeepsPreviousValue(): void
    {
        SettingsService::saveUpload(['max_mb' => 256]);
        $tooSmall = SettingsService::saveUpload(['max_mb' => 0]);
        $this->assertFalse($tooSmall['ok']);
        $this->assertSame(256, SettingsService::upload()['max_mb']);
        $tooBig = SettingsService::saveUpload(['max_mb' => 10241]);
        $this->assertFalse($tooBig['ok']);
        $this->assertSame(256, SettingsService::upload()['max_mb']);
    }

    public function testUploadLimitClampsCorruptedStoredValue(): void
    {
        Settings::update('upload_limit', ['max_mb' => -50]);
        $this->assertSame(SettingsService::MAX_UPLOAD_MB_MIN, SettingsService::upload()['max_mb']);
        Settings::update('upload_limit', ['max_mb' => 999999]);
        $this->assertSame(SettingsService::MAX_UPLOAD_MB_MAX, SettingsService::upload()['max_mb']);
    }
}

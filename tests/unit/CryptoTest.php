<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Config;
use App\Support\Crypto;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    public function testEncodeDecodeId(): void
    {
        $enc = Crypto::encodeId('USER_123');
        $this->assertNotSame('USER_123', $enc);
        $this->assertSame('USER_123', Crypto::decodeId($enc));
    }

    public function testHistoricalTokenCompatibility(): void
    {
        // 历史加密分享 token 必须能解出用户 id
        $this->assertSame('AC2026', Crypto::decryptWithKeyRing('73tdI4MTBO7eBHuiHP0'));
    }

    public function testKeyRingFallback(): void
    {
        $legacy = Crypto::encrypt('legacy-id', 'E', 'old-key');
        $ring = Config::get('app_keys', []);
        // 未配置旧密钥环时应解不出（返回空）
        $this->assertSame('', Crypto::decryptWithKeyRing($legacy));
        $this->assertIsArray($ring);
    }
}

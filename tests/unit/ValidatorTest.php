<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Security;
use App\Support\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testUid(): void
    {
        $this->assertTrue(Validator::uid('AC2026'));
        $this->assertTrue(Validator::uid('user_01-x'));
        $this->assertFalse(Validator::uid(''));
        $this->assertFalse(Validator::uid('../etc'));
        $this->assertFalse(Validator::uid(str_repeat('a', 65)));
    }

    public function testFileName(): void
    {
        $this->assertTrue(Validator::fileName('报告 2026.pdf'));
        $this->assertFalse(Validator::fileName('../evil.txt'));
        $this->assertFalse(Validator::fileName('a/b.txt'));
        $this->assertFalse(Validator::fileName("bad\r\nname.txt"));
        $this->assertFalse(Validator::fileName(''));
        $this->assertSame('evil.txt', Validator::fileNameNormalize('..\\..\\evil.txt'));
    }

    public function testOrderAndDate(): void
    {
        $this->assertTrue(Validator::orderNo('CS20261219001'));
        $this->assertFalse(Validator::orderNo('a b'));
        $this->assertFalse(Validator::orderNo('a/b'));
        $this->assertTrue(Validator::dateTime('2026-12-20 12:00:00'));
        $this->assertFalse(Validator::dateTime('2026/12/20'));
    }

    public function testAssetUrl(): void
    {
        $this->assertTrue(Validator::safeRelativeAsset('/ast/photo/bg.jpg'));
        $this->assertTrue(Validator::safeRelativeAsset('null'));
        $this->assertFalse(Validator::safeRelativeAsset('javascript:alert(1)'));
        $this->assertFalse(Validator::safeRelativeAsset("x\" onerror=\"alert(1)"));
    }

    public function testSecurityEncoding(): void
    {
        $this->assertSame('&lt;script&gt;', Security::h('<script>'));
        $disposition = Security::contentDisposition("a\r\nb;\"evil.txt");
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
        $this->assertStringContainsString('filename*=UTF-8', $disposition);
    }
}

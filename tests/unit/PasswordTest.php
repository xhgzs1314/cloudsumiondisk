<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Password;
use PHPUnit\Framework\TestCase;

final class PasswordTest extends TestCase
{
    public function testBcryptRoundTrip(): void
    {
        $hash = Password::hash('secret123');
        $this->assertStringStartsWith('$2y$', $hash);
        $this->assertNotSame('secret123', $hash);
        $this->assertTrue(Password::verify('secret123', $hash));
        $this->assertFalse(Password::verify('wrong', $hash));
    }

    public function testLegacyFormats(): void
    {
        $this->assertTrue(Password::verify('secret123', md5('secret123')));
        $this->assertTrue(Password::verify('secret123', 'secret123'));
        $this->assertFalse(Password::verify('wrong', 'secret123'));
        $this->assertFalse(Password::verify('anything', ''));
    }
}

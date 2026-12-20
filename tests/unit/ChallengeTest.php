<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Challenge;
use PHPUnit\Framework\TestCase;

final class ChallengeTest extends TestCase
{
    public function testEvalSafeArithmetic(): void
    {
        $this->assertSame(7, Challenge::evalSafe('1 + 2 * 3'));
        $this->assertSame(5, Challenge::evalSafe('10 - 3 - 2'));
        $this->assertSame(4, Challenge::evalSafe('8 / 2'));
        $this->assertSame(2, Challenge::evalSafe('10 / 4'));
    }

    public function testEvalSafeRejectsInjection(): void
    {
        $this->assertNull(Challenge::evalSafe('1;system(id)'));
        $this->assertNull(Challenge::evalSafe('phpinfo()'));
        $this->assertNull(Challenge::evalSafe('(1+2)*3'));
        $this->assertNull(Challenge::evalSafe('1 / 0'));
        $this->assertNull(Challenge::evalSafe('1 + abc'));
        $this->assertNull(Challenge::evalSafe(''));
    }

    public function testSignAndVerify(): void
    {
        $sig = Challenge::sign('1 + 2', 3);
        $this->assertTrue(Challenge::verify('1 + 2', '3', $sig));
        $this->assertFalse(Challenge::verify('1 + 2', '4', $sig));
        $this->assertFalse(Challenge::verify('1 + 3', '4', $sig));
        $this->assertFalse(Challenge::verify('1 + 2', '3', 'deadbeef'));
    }

    public function testGenerateProducesVerifiableChallenge(): void
    {
        $challenge = Challenge::generate(2, 10);
        $this->assertNotSame('', $challenge['expression']);
        $this->assertTrue(Challenge::verify($challenge['expression'], (string)$challenge['result'], $challenge['sig']));
    }
}

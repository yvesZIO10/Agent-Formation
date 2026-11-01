<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Domain\ValueObjects\AccessPolicyMode;
use PHPUnit\Framework\TestCase;

final class AccessPolicyModeTest extends TestCase
{
    private mixed $previousEnv;
    private string|false $previousProcess;

    protected function setUp(): void
    {
        $this->previousEnv = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $this->previousProcess = getenv('ACCESS_POLICY_MODE');
    }

    protected function tearDown(): void
    {
        unset($_ENV['ACCESS_POLICY_MODE']);
        if ($this->previousEnv !== null) {
            $_ENV['ACCESS_POLICY_MODE'] = $this->previousEnv;
        }
        putenv($this->previousProcess === false ? 'ACCESS_POLICY_MODE' : 'ACCESS_POLICY_MODE=' . $this->previousProcess);
    }

    public function testAServerWithoutTheSettingEnforcesSharing(): void
    {
        unset($_ENV['ACCESS_POLICY_MODE']);
        putenv('ACCESS_POLICY_MODE');

        self::assertSame(AccessPolicyMode::ENFORCE, AccessPolicyMode::current());
    }

    /** @dataProvider unreadableValues */
    public function testAnEmptyOrMistypedValueEnforcesSharing(string $value): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = $value;

        self::assertSame(AccessPolicyMode::ENFORCE, AccessPolicyMode::current());
    }

    /** @return iterable<string,array{string}> */
    public static function unreadableValues(): iterable
    {
        yield 'empty' => [''];
        yield 'typo' => ['shadw'];
        yield 'other word' => ['off'];
    }

    public function testShadowStaysAvailableWhenAskedForExplicitly(): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = ' Shadow ';

        self::assertSame(AccessPolicyMode::SHADOW, AccessPolicyMode::current());
    }

    public function testTheProcessEnvironmentIsReadWhenDotenvLeftNothing(): void
    {
        unset($_ENV['ACCESS_POLICY_MODE']);
        putenv('ACCESS_POLICY_MODE=shadow');

        self::assertSame(AccessPolicyMode::SHADOW, AccessPolicyMode::current());
    }
}

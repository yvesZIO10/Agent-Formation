<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

final class EnvHelperTest extends TestCase
{
    private const NAME = 'AVATAWORK_ENV_HELPER_TEST';

    protected function tearDown(): void
    {
        putenv(self::NAME);
        unset($_ENV[self::NAME]);
    }

    public function testDotenvValueWins(): void
    {
        putenv(self::NAME . '=process');
        $_ENV[self::NAME] = 'dotenv';

        self::assertSame('dotenv', env(self::NAME));
    }

    public function testProcessValueIsReadWhenDotenvLacksIt(): void
    {
        putenv(self::NAME . '=process');

        self::assertSame('process', env(self::NAME));
    }

    public function testFallbackWhenNeitherIsSet(): void
    {
        self::assertSame('fallback', env(self::NAME, 'fallback'));
    }
}

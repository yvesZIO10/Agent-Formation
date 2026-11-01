<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Config\ProviderRemoteAssetConfigurationGuard;

final class ProviderRemoteAssetConfigurationGuardTest extends TestCase
{
    public function testDisabledRemoteAssetsNeedNoSweeper(): void
    {
        ProviderRemoteAssetConfigurationGuard::assertSafe(false, false);
        self::addToAssertionCount(1);
    }

    public function testRemoteAssetsCannotStartWithoutSweeper(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('temporary-input sweeper');

        ProviderRemoteAssetConfigurationGuard::assertSafe(true, false);
    }

    public function testRemoteAssetsAcceptAnExplicitSweeperGate(): void
    {
        ProviderRemoteAssetConfigurationGuard::assertSafe(true, true);
        self::addToAssertionCount(1);
    }
}

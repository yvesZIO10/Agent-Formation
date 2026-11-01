<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Config\ProviderWebhookConfigurationGuard;

final class ProviderWebhookConfigurationGuardTest extends TestCase
{
    public function testDisabledWebhooksDoNotRequireSodium(): void
    {
        ProviderWebhookConfigurationGuard::assertSafe(false, false);

        self::addToAssertionCount(1);
    }

    public function testEnabledWebhooksRequireSodium(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'SECURITY_PROVIDER_WEBHOOKS_ENABLED requires ext-sodium'
        );

        ProviderWebhookConfigurationGuard::assertSafe(true, false);
    }

    public function testEnabledWebhooksAreAcceptedWhenSodiumIsLoaded(): void
    {
        ProviderWebhookConfigurationGuard::assertSafe(true, true);

        self::addToAssertionCount(1);
    }
}

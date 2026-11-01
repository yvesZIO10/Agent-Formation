<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use RuntimeException;

final class ProviderWebhookConfigurationGuard
{
    public static function assertSafe(
        bool $webhooksEnabled,
        ?bool $sodiumLoaded = null,
    ): void {
        if (!$webhooksEnabled) {
            return;
        }

        $sodiumLoaded ??= extension_loaded('sodium');
        if (!$sodiumLoaded) {
            throw new RuntimeException(
                'Unsafe provider webhook configuration: SECURITY_PROVIDER_WEBHOOKS_ENABLED requires ext-sodium.'
            );
        }
    }
}

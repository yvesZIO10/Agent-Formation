<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use RuntimeException;

final class ProviderRemoteAssetConfigurationGuard
{
    public static function assertSafe(
        bool $remoteAssetsEnabled,
        bool $lumaSweeperEnabled,
    ): void {
        if ($remoteAssetsEnabled && !$lumaSweeperEnabled) {
            throw new RuntimeException(
                'Unsafe provider configuration: remote assets require the '
                . 'Luma temporary-input sweeper.'
            );
        }
    }
}

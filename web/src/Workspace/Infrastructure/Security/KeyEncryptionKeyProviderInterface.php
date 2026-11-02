<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

use SensitiveParameter;

/**
 * Versioned KEK boundary.
 *
 * Production deployments may replace the environment implementation with a
 * KMS/Vault adapter without exporting raw KEK material to the application.
 */
interface KeyEncryptionKeyProviderInterface
{
    public function assertReady(): void;

    public function currentVersion(): int;

    public function wrapDek(
        #[SensitiveParameter] string $dek,
        string $aad,
        int $version,
    ): WrappedDek;

    public function unwrapDek(WrappedDek $wrappedDek, string $aad): string;

    public function fingerprint(
        #[SensitiveParameter] string $digest,
        string $context,
        int $version,
    ): string;
}

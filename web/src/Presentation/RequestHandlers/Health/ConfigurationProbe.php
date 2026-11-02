<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Throwable;
use Workspace\Infrastructure\Security\KeyEncryptionKeyProviderInterface;

/**
 * Whether the secrets the application cannot work without are present:
 * the session signing key and the audit and key encryption keyrings. Only a boolean is
 * exposed; values, versions and key material are never reported.
 */
final class ConfigurationProbe
{
    public function __construct(
        private KeyEncryptionKeyProviderInterface $keyEncryptionKeys,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) env('JWT_TOKEN', '')) !== ''
            && (int) env('AUDIT_LOG_HMAC_CURRENT_VERSION', 0) >= 1
            && trim((string) env('AUDIT_LOG_HMAC_KEYS', '{}')) !== '{}'
            && $this->keyEncryptionKeyringIsReady();
    }

    /**
     * The provider in use answers: the keyring may come from OPTION_KEK_KEYRING,
     * from the protected file OPTION_KEK_KEYRING_FILE (the recette) or from a
     * KMS adapter; reading the environment variable alone took a working
     * server out of service.
     */
    private function keyEncryptionKeyringIsReady(): bool
    {
        try {
            $this->keyEncryptionKeys->assertReady();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}

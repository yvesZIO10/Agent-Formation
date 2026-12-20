<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use RuntimeException;

final class ProductionConfigurationGuard
{
    public static function assertSafe(
        string $environment,
        bool $debugging,
        bool $caching,
        string $jwtSecret,
        string $auditKeyring = '{}',
        int $auditKeyVersion = 0,
    ): void {
        if (strtolower(trim($environment)) !== 'prod') {
            return;
        }

        if ($debugging) {
            throw new RuntimeException(
                'Unsafe production configuration: DEBUG must be disabled.'
            );
        }

        if (!$caching) {
            throw new RuntimeException(
                'Unsafe production configuration: CACHE must be enabled.'
            );
        }

        if (strlen($jwtSecret) < 32) {
            throw new RuntimeException(
                'Unsafe production configuration: JWT_TOKEN must contain at least 32 characters.'
            );
        }

        $keys = json_decode($auditKeyring, true);
        $encodedKey = is_array($keys)
            ? ($keys[(string) $auditKeyVersion] ?? null)
            : null;
        $key = is_string($encodedKey)
            ? base64_decode($encodedKey, true)
            : false;
        if (
            $auditKeyVersion < 1
            || !is_string($key)
            || strlen($key) < 32
        ) {
            throw new RuntimeException(
                'Unsafe production configuration: the security audit keyring is invalid.'
            );
        }
    }

    /**
     * The demo browser and the webinar relay open pages chosen by clients: in
     * production each one holds a secret of its own, never the session key.
     *
     * @param array<string,string> $secrets variable name => value
     */
    public static function assertSideServiceSecrets(
        string $environment,
        string $jwtSecret,
        array $secrets,
    ): void {
        if (strtolower(trim($environment)) !== 'prod') {
            return;
        }

        foreach ($secrets as $name => $secret) {
            if (strlen($secret) < 32 || hash_equals($jwtSecret, $secret)) {
                throw new RuntimeException(sprintf(
                    'Unsafe production configuration: %s must be a secret of its own, '
                    . 'at least 32 characters and never JWT_TOKEN.',
                    $name,
                ));
            }
        }
    }

    /**
     * Invitations, receipts and password resets must reach people: in
     * production, neither the local catcher nor the silent NullTransport.
     */
    public static function assertMailerIsReal(
        string $environment,
        ?string $transport,
        ?string $host,
    ): void {
        if (strtolower(trim($environment)) !== 'prod') {
            return;
        }

        $host = strtolower(trim((string) $host));
        if (
            $transport !== 'smtp'
            || in_array($host, ['', 'mailpit', 'localhost', '127.0.0.1', '::1'], true)
        ) {
            throw new RuntimeException(
                'Unsafe production configuration: no real SMTP server is configured.'
                . ' Set MAIL_TRANSPORT=smtp, SMTP_HOST and SMTP_PORT in .env.'
            );
        }
    }
}

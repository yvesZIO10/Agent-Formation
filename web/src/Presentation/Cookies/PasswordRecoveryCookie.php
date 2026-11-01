<?php

declare(strict_types=1);

namespace Presentation\Cookies;

use DateTimeImmutable;

/**
 * Short-lived, path-scoped bearer used after the recovery link is exchanged.
 *
 * Keeping the recovery token in an HttpOnly cookie removes it from the reset
 * page URL and DOM, where analytics or other browser scripts could observe it.
 */
final class PasswordRecoveryCookie extends Cookie
{
    private const NAME_PREFIX = 'recovery_';
    public const SECURE_TRANSPORT = 'secure';
    public const TTL_SECONDS = 900;

    public function __construct(
        string $userId,
        string $token,
        DateTimeImmutable $expiresAt,
        string $transportSecurity = '',
    ) {
        $secure = strtolower(trim((string) env('ENVIRONMENT', 'install')))
            === 'prod'
            || $transportSecurity === self::SECURE_TRANSPORT;

        parent::__construct(
            self::nameForUser($userId),
            $token,
            $expiresAt,
            self::pathForUser($userId),
            '',
            secure: $secure,
            httpOnly: true,
            sameSite: 'strict',
        );
    }

    public static function nameForUser(string $userId): string
    {
        return (string) env('COOKIE_PREFIX', '')
            . self::NAME_PREFIX
            . substr(hash('sha256', strtolower($userId)), 0, 24);
    }

    public static function pathForUser(string $userId): string
    {
        return '/api/auth/recovery/' . rawurlencode(strtolower($userId));
    }
}

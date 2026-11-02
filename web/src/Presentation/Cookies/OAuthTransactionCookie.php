<?php

declare(strict_types=1);

namespace Presentation\Cookies;

use DateTimeImmutable;
use Psr\Http\Message\ServerRequestInterface;

final class OAuthTransactionCookie extends Cookie
{
    private const NAME_PREFIX = 'oauth_tx_';

    public function __construct(
        string $state,
        string $browserBinding,
        DateTimeImmutable $expiresAt,
        string $provider,
        ?string $path = null,
    ) {
        $secure = (new CookieSecurityPolicy())->isSecure();
        $prefix = (string) env('COOKIE_PREFIX', '');

        parent::__construct(
            $prefix . self::nameForState($state),
            $browserBinding,
            $expiresAt,
            $path ?? '/auth/' . rawurlencode($provider),
            '',
            secure: $secure,
            httpOnly: true,
            sameSite: 'lax',
        );
    }

    public static function valueFromRequest(
        ServerRequestInterface $request,
        string $state,
    ): ?string {
        $prefix = (string) env('COOKIE_PREFIX', '');
        $value = $request->getCookieParams()[$prefix . self::nameForState($state)] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function nameForState(string $state): string
    {
        return self::NAME_PREFIX . substr(hash('sha256', $state), 0, 24);
    }
}

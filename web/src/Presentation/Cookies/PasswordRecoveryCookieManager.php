<?php

declare(strict_types=1);

namespace Presentation\Cookies;

use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Creates and reads the short-lived cookie used after a recovery-link exchange.
 */
final class PasswordRecoveryCookieManager
{
    private const PLACEHOLDER_TOKEN = 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
    private bool $siteIsSecure;

    public function __construct(
        #[Inject('option.site.is_secure')]
        mixed $siteIsSecure = null,
    ) {
        $this->siteIsSecure = filter_var(
            $siteIsSecure,
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    public function issue(
        string $userId,
        string $token,
        DateTimeImmutable $expiresAt,
    ): string {
        return $this->create($userId, $token, $expiresAt)->toHeaderValue();
    }

    public function valueFromRequest(
        ServerRequestInterface $request,
        string $userId,
    ): ?string {
        $cookie = $this->placeholder($userId);
        $value = $request->getCookieParams()[$cookie->getName()] ?? null;

        return is_string($value)
            && preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $value) === 1
                ? $value
                : null;
    }

    public function expiredHeader(string $userId): string
    {
        return $this->placeholder($userId)->toHeaderValue(true);
    }

    private function placeholder(string $userId): PasswordRecoveryCookie
    {
        return $this->create(
            $userId,
            self::PLACEHOLDER_TOKEN,
            new DateTimeImmutable('@1'),
        );
    }

    private function create(
        string $userId,
        string $token,
        DateTimeImmutable $expiresAt,
    ): PasswordRecoveryCookie {
        return new PasswordRecoveryCookie(
            $userId,
            $token,
            $expiresAt,
            $this->siteIsSecure ? PasswordRecoveryCookie::SECURE_TRANSPORT : '',
        );
    }
}

<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use DateTimeImmutable;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;

final class OAuthTransaction
{
    public const INTENT_LOGIN = 'login';
    public const INTENT_LINK = 'link';

    public function __construct(
        public readonly string $state,
        public readonly string $provider,
        public readonly string $codeVerifier,
        public readonly string $codeChallenge,
        public readonly ?string $nonce,
        public readonly string $browserBinding,
        public readonly DateTimeImmutable $expiresAt,
        public readonly string $intent = self::INTENT_LOGIN,
        public readonly ?Id $linkUserId = null,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $provider)) {
            throw new InvalidArgumentException('Invalid OAuth provider identifier.');
        }

        if (
            !in_array($intent, [
            self::INTENT_LOGIN,
            self::INTENT_LINK,
            ], true)
        ) {
            throw new InvalidArgumentException('Invalid OAuth transaction intent.');
        }

        if ($intent === self::INTENT_LINK && $linkUserId === null) {
            throw new InvalidArgumentException('OAuth link transactions require a user.');
        }
        if (
            $linkUserId !== null && !in_array($intent, [
            self::INTENT_LINK,
            ], true)
        ) {
            throw new InvalidArgumentException('This OAuth intent cannot bind a user.');
        }
    }

    public function isAccountLink(): bool
    {
        return $this->intent === self::INTENT_LINK;
    }
}

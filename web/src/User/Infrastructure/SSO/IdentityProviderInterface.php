<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use Psr\Http\Message\UriInterface;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\Exceptions\InvalidCodeException;

interface IdentityProviderInterface
{
    /**
     * Get name of the identity provider. Will be shown in the UI.
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Get icon source of the identity provider. Will be shown in the UI.
     * @return string
     */
    public function getIconSrc(): string;

    /**
     * Get the URL to redirect to for authentication.
     * @return UriInterface
     */
    public function getAuthUrl(OAuthTransaction $transaction): UriInterface;

    /** Whether this provider returns a signed OpenID Connect ID token. */
    public function isOpenIdConnect(): bool;

    /** Whether an authorization request can force provider reauthentication. */
    public function supportsAccountLinking(): bool;

    /**
     * @param string $code
     * @param array $params
     * @return UserEntity
     * @throws InvalidCodeException
     */
    public function getUser(
        string $code,
        OAuthTransaction $transaction,
        array $params = [],
    ): UserEntity;
}

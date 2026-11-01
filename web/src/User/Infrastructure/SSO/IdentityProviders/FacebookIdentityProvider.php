<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO\IdentityProviders;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Override;
use Psr\Http\Message\UriInterface;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\Exceptions\UnverifiedProviderEmailException;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\OAuthTransaction;

class FacebookIdentityProvider implements IdentityProviderInterface
{
    private const VERSION = 'v18.0';

    private array $scopes = [
        'email',
        'public_profile',
    ];

    public function __construct(
        private IdentityProviderHelper $helper,
        #[Inject('option.facebook.app_id')]
        private ?string $clientId = null,
    ) {
    }

    #[Override]
    public function getName(): string
    {
        return 'Facebook';
    }

    #[Override]
    public function getIconSrc(): string
    {
        return 'assets/icons/facebook.svg';
    }

    /**
     * @inheritdoc
     * @throws InvalidArgumentException
     */
    #[Override]
    public function getAuthUrl(OAuthTransaction $transaction): UriInterface
    {
        return $this->helper->generateAuthUrl(
            'facebook',
            "https://www.facebook.com/" . self::VERSION . "/dialog/oauth",
            $this->clientId,
            implode(' ', $this->scopes),
            $transaction,
        );
    }

    #[Override]
    public function isOpenIdConnect(): bool
    {
        return false;
    }

    #[Override]
    public function supportsAccountLinking(): bool
    {
        // The current Graph response does not provide a verified-email claim.
        return false;
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     */
    #[Override]
    public function getUser(
        string $code,
        OAuthTransaction $transaction,
        array $params = [],
    ): UserEntity {
        throw new UnverifiedProviderEmailException(
            'Facebook SSO is disabled until verified email evidence is available.'
        );
    }
}

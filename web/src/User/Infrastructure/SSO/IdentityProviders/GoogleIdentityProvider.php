<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO\IdentityProviders;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use InvalidArgumentException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\Exceptions\InvalidCodeException;
use User\Infrastructure\SSO\FederatedIdentityProfile;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OidcTokenVerifierInterface;

class GoogleIdentityProvider implements IdentityProviderInterface
{
    private array $scopes = [
        'openid',
        'email',
        'profile',
    ];

    public function __construct(
        private IdentityProviderHelper $helper,
        private OidcTokenVerifierInterface $idTokens,
        private ClientInterface $client,
        private RequestFactoryInterface $factory,
        #[Inject('option.google.client_id')]
        private ?string $clientId = null,
        #[Inject('option.google.client_secret')]
        private ?string $clientSecret = null,
    ) {
    }

    #[Override]
    public function getName(): string
    {
        return 'Google';
    }

    #[Override]
    public function getIconSrc(): string
    {
        return 'assets/icons/google.svg';
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     */
    #[Override]
    public function getAuthUrl(OAuthTransaction $transaction): UriInterface
    {
        return $this->helper->generateAuthUrl(
            'google',
            "https://accounts.google.com/o/oauth2/v2/auth",
            $this->clientId,
            implode(' ', $this->scopes),
            $transaction,
            $transaction->isAccountLink() ? ['prompt' => 'login'] : [],
        );
    }

    #[Override]
    public function isOpenIdConnect(): bool
    {
        return true;
    }

    #[Override]
    public function supportsAccountLinking(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     * @throws RuntimeException
     * @throws NoHandlerFoundException
     */
    #[Override]
    public function getUser(
        string $code,
        OAuthTransaction $transaction,
        array $params = [],
    ): UserEntity {
        $tokens = $this->helper->exchangeCode(
            'google',
            'https://oauth2.googleapis.com/token',
            $this->clientId,
            $this->clientSecret,
            $code,
            $transaction,
        );
        if ($tokens->idToken === null || $transaction->nonce === null) {
            throw new InvalidCodeException($code);
        }

        $claims = $this->idTokens->verify(
            'google',
            $tokens->idToken,
            (string) $this->clientId,
            $transaction->nonce,
        );
        $info = $this->getUserByToken($tokens->accessToken);
        if (
            !isset($info->sub)
            || !is_string($info->sub)
            || !hash_equals($claims->subject, $info->sub)
        ) {
            throw new InvalidCodeException($code);
        }

        return $this->helper->resolveUser(
            'google',
            new FederatedIdentityProfile(
                $claims->subject,
                isset($info->email) && is_string($info->email) ? $info->email : '',
                isset($info->given_name) && is_string($info->given_name) && trim($info->given_name) !== ''
                    ? trim($info->given_name)
                    : 'Google',
                isset($info->family_name) && is_string($info->family_name) && trim($info->family_name) !== ''
                    ? trim($info->family_name)
                    : 'User',
                ($info->email_verified ?? false) === true,
            ),
            $transaction,
            $params,
        );
    }

    /**
     * @param string $token
     * @return object
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     * @throws RuntimeException
     */
    private function getUserByToken(string $token): object
    {
        $req = $this->factory->createRequest(
            'GET',
            'https://www.googleapis.com/oauth2/v3/userinfo'
        );

        $res = $this->client->sendRequest(
            $req->withHeader('Authorization', 'Bearer ' . $token)
        );

        if ($res->getStatusCode() !== StatusCode::OK->value) {
            throw new RuntimeException('Google userinfo request failed.');
        }
        $data = json_decode(
            $res->getBody()->getContents(),
            false,
            512,
            JSON_THROW_ON_ERROR
        );
        if (!is_object($data)) {
            throw new RuntimeException('Google userinfo response is invalid.');
        }

        return $data;
    }
}

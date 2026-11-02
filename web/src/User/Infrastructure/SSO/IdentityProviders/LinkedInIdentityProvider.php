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

class LinkedInIdentityProvider implements IdentityProviderInterface
{
    private array $scopes = [
        'openid',
        'profile',
        'email',
    ];

    public function __construct(
        private IdentityProviderHelper $helper,
        private OidcTokenVerifierInterface $idTokens,
        private ClientInterface $client,
        private RequestFactoryInterface $factory,
        #[Inject('option.linkedin.client_id')]
        private ?string $clientId = null,
        #[Inject('option.linkedin.client_secret')]
        private ?string $clientSecret = null,
    ) {
    }

    #[Override]
    public function getName(): string
    {
        return 'LinkedIn';
    }

    #[Override]
    public function getIconSrc(): string
    {
        return 'assets/icons/linkedin.svg';
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     */
    #[Override]
    public function getAuthUrl(OAuthTransaction $transaction): UriInterface
    {
        return $this->helper->generateAuthUrl(
            'linkedin',
            "https://www.linkedin.com/oauth/v2/authorization",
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
            'linkedin',
            'https://www.linkedin.com/oauth/v2/accessToken',
            $this->clientId,
            $this->clientSecret,
            $code,
            $transaction,
        );
        if ($tokens->idToken === null || $transaction->nonce === null) {
            throw new InvalidCodeException($code);
        }
        $claims = $this->idTokens->verify(
            'linkedin',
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

        if (!isset($info->email) || !is_string($info->email) || trim($info->email) === '') {
            throw new InvalidCodeException($code);
        }

        $name = isset($info->name) && is_string($info->name)
            ? trim($info->name)
            : '';
        $firstName = isset($info->given_name) && is_string($info->given_name)
            ? trim($info->given_name)
            : '';
        $lastName = isset($info->family_name) && is_string($info->family_name)
            ? trim($info->family_name)
            : '';

        if ($firstName === '' && $name !== '') {
            $parts = preg_split('/\s+/', $name) ?: [];
            $firstName = array_shift($parts) ?: '';
            $lastName = $lastName !== '' ? $lastName : trim(implode(' ', $parts));
        }

        if ($firstName === '') {
            $firstName = strtok($info->email, '@') ?: 'LinkedIn';
        }

        if ($lastName === '') {
            $lastName = 'User';
        }

        return $this->helper->resolveUser(
            'linkedin',
            new FederatedIdentityProfile(
                $claims->subject,
                $info->email,
                $firstName,
                $lastName,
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
            'https://api.linkedin.com/v2/userinfo'
        );

        $res = $this->client->sendRequest(
            $req->withHeader('Authorization', 'Bearer ' . $token)
        );

        if ($res->getStatusCode() !== StatusCode::OK->value) {
            throw new RuntimeException('LinkedIn userinfo request failed.');
        }

        $data = json_decode(
            $res->getBody()->getContents(),
            false,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_object($data)) {
            throw new RuntimeException('LinkedIn userinfo response is invalid.');
        }

        return $data;
    }
}

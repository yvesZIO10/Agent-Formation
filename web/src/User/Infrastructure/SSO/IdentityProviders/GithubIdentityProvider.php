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
use User\Infrastructure\SSO\FederatedIdentityProfile;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\OAuthTransaction;

class GithubIdentityProvider implements IdentityProviderInterface
{
    private array $scopes = [
        'user:email',
    ];

    public function __construct(
        private IdentityProviderHelper $helper,
        private ClientInterface $client,
        private RequestFactoryInterface $factory,
        #[Inject('option.github.client_id')]
        private ?string $clientId = null,
        #[Inject('option.github.client_secret')]
        private ?string $clientSecret = null,
    ) {
    }

    #[Override]
    public function getName(): string
    {
        return 'Github';
    }

    #[Override]
    public function getIconSrc(): string
    {
        return 'assets/icons/github.svg';
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     */
    #[Override]
    public function getAuthUrl(OAuthTransaction $transaction): UriInterface
    {
        return $this->helper->generateAuthUrl(
            'github',
            "https://github.com/login/oauth/authorize",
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
        // GitHub OAuth does not provide a portable prompt=login guarantee.
        return false;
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
            'github',
            'https://github.com/login/oauth/access_token',
            $this->clientId,
            $this->clientSecret,
            $code,
            $transaction,
        );

        $info = $this->getUserByToken($tokens->accessToken);

        $fullName = explode(' ', $info->name);
        $firstName = reset($fullName);
        $lastName = implode(' ', array_slice($fullName, 1));

        if (trim($lastName) === '') {
            $lastName = $info->login;
        }

        return $this->helper->resolveUser(
            'github',
            new FederatedIdentityProfile(
                (string) $info->id,
                $info->email,
                is_string($firstName) && trim($firstName) !== '' ? trim($firstName) : $info->login,
                trim($lastName) !== '' ? trim($lastName) : 'User',
                $info->verified === true,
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
        // Get user info
        $req = $this->factory
            ->createRequest('GET', 'https://api.github.com/user')
            ->withHeader('Authorization', 'token ' . $token)
            ->withHeader('Accept', 'application/vnd.github.v3+json');

        $res = $this->client->sendRequest($req);
        if ($res->getStatusCode() !== StatusCode::OK->value) {
            throw new RuntimeException('GitHub profile request failed.');
        }
        $info = json_decode(
            $res->getBody()->getContents(),
            false,
            512,
            JSON_THROW_ON_ERROR
        );
        if (
            !is_object($info)
            || !isset($info->id, $info->login)
            || (!is_int($info->id) && !is_string($info->id))
            || !is_string($info->login)
            || trim($info->login) === ''
        ) {
            throw new RuntimeException('GitHub profile response is invalid.');
        }

        // Get user emails
        $req = $this->factory
            ->createRequest('GET', 'https://api.github.com/user/emails')
            ->withHeader('Authorization', 'token ' . $token)
            ->withHeader('Accept', 'application/vnd.github.v3+json');

        $res = $this->client->sendRequest($req);
        if ($res->getStatusCode() !== StatusCode::OK->value) {
            throw new RuntimeException('GitHub email request failed.');
        }
        $emails = json_decode(
            $res->getBody()->getContents(),
            false,
            512,
            JSON_THROW_ON_ERROR
        );
        if (!is_array($emails)) {
            throw new RuntimeException('GitHub email response is invalid.');
        }

        // Find primary email
        $emails = array_filter(
            $emails,
            static fn(mixed $email): bool => is_object($email)
                && ($email->primary ?? false) === true
        );

        // Return user info
        $email = reset($emails);
        if (
            !is_object($email)
            || !isset($email->email, $email->verified)
            || !is_string($email->email)
            || !is_bool($email->verified)
        ) {
            throw new RuntimeException('GitHub primary email is unavailable.');
        }
        return (object)[
            'id' => $info->id,
            'email' => $email->email,
            'verified' => $email->verified,
            'name' => isset($info->name) && is_string($info->name)
                ? $info->name
                : $info->login,
            'login' => $info->login,
        ];
    }
}

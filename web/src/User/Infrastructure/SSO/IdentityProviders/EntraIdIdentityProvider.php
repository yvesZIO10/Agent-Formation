<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO\IdentityProviders;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\Exceptions\InvalidCodeException;
use User\Infrastructure\SSO\FederatedIdentityProfile;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OidcTokenVerifierInterface;

/**
 * Lot 14, PR 14.3: Microsoft Entra ID (Azure AD v2.0) OpenID Connect identity provider
 * built on `FederatedIdentityService` with strict JWKS, `iss`, `tid`, `aud`, and `nonce` verification.
 */
class EntraIdIdentityProvider implements IdentityProviderInterface
{
    private array $scopes = [
        'openid',
        'email',
        'profile',
    ];

    public function __construct(
        private IdentityProviderHelper $helper,
        private OidcTokenVerifierInterface $idTokens,
        #[Inject('option.microsoft.client_id')]
        private ?string $clientId = null,
        #[Inject('option.microsoft.client_secret')]
        private ?string $clientSecret = null,
        #[Inject('option.microsoft.tenant_id')]
        private ?string $tenantId = null,
    ) {
    }

    #[Override]
    public function getName(): string
    {
        return 'Microsoft Entra ID';
    }

    #[Override]
    public function getIconSrc(): string
    {
        return 'assets/icons/microsoft.svg';
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     */
    #[Override]
    public function getAuthUrl(OAuthTransaction $transaction): UriInterface
    {
        $tenant = $this->resolvedTenant();

        return $this->helper->generateAuthUrl(
            'microsoft',
            "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/authorize",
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
        $tenant = $this->resolvedTenant();
        $tokens = $this->helper->exchangeCode(
            'microsoft',
            "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token",
            $this->clientId,
            $this->clientSecret,
            $code,
            $transaction,
        );
        if ($tokens->idToken === null || $transaction->nonce === null) {
            throw new InvalidCodeException($code);
        }

        $verified = $this->idTokens->verify(
            'microsoft',
            $tokens->idToken,
            (string) $this->clientId,
            $transaction->nonce,
        );
        $raw = $verified->claims;

        // If a specific single-tenant ID is configured, enforce `tid` match.
        if (
            $tenant !== 'common'
            && $tenant !== 'organizations'
            && (!isset($raw->tid) || !is_string($raw->tid) || !hash_equals($tenant, $raw->tid))
        ) {
            throw new InvalidCodeException($code);
        }

        // Stable Entra subject: prefer tenant+oid pair when present, fallback to OIDC `sub`.
        $oid = isset($raw->oid) && is_string($raw->oid) && trim($raw->oid) !== '' ? trim($raw->oid) : null;
        $tid = isset($raw->tid) && is_string($raw->tid) && trim($raw->tid) !== '' ? trim($raw->tid) : null;
        $subject = ($oid !== null && $tid !== null) ? "{$tid}:{$oid}" : $verified->subject;

        $email = '';
        if (isset($raw->email) && is_string($raw->email) && trim($raw->email) !== '') {
            $email = trim($raw->email);
        } elseif (isset($raw->preferred_username) && is_string($raw->preferred_username) && str_contains($raw->preferred_username, '@')) {
            $email = trim($raw->preferred_username);
        }

        $given = isset($raw->given_name) && is_string($raw->given_name) ? trim($raw->given_name) : '';
        $family = isset($raw->family_name) && is_string($raw->family_name) ? trim($raw->family_name) : '';
        if ($given === '' && isset($raw->name) && is_string($raw->name)) {
            $parts = preg_split('/\s+/', trim($raw->name), 2);
            $given = is_array($parts) && isset($parts[0]) && $parts[0] !== '' ? $parts[0] : 'Microsoft';
            $family = $family !== '' ? $family : (is_array($parts) && isset($parts[1]) && $parts[1] !== '' ? $parts[1] : 'User');
        }
        if ($given === '') {
            $given = 'Microsoft';
        }
        if ($family === '') {
            $family = 'User';
        }

        // Entra verifies tid/oid; emailVerified stays false unless explicitly claimed by Entra (`xms_edov`).
        $emailVerified = ($raw->xms_edov ?? false) === true;

        return $this->helper->resolveUser(
            'microsoft',
            new FederatedIdentityProfile(
                $subject,
                $email,
                $given,
                $family,
                $emailVerified,
            ),
            $transaction,
            $params,
        );
    }

    private function resolvedTenant(): string
    {
        $clean = trim((string) $this->tenantId);
        if (
            $clean !== ''
            && (
                $clean === 'common'
                || $clean === 'organizations'
                || preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $clean) === 1
            )
        ) {
            return $clean;
        }

        return 'common';
    }
}

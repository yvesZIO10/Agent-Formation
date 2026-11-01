<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UriFactory;
use Microsoft\Application\Security\MicrosoftClientCredentialProviderInterface;
use Microsoft\Application\Security\MicrosoftOidcClaimsValidator;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Infrastructure\Identity\MicrosoftSsoIdentityProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use ReflectionClass;
use Shared\Domain\ValueObjects\Id;
use User\Infrastructure\SSO\FederatedIdentityService;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\OAuthRedirectUriPolicy;
use User\Infrastructure\SSO\OAuthTransaction;

final class MicrosoftSsoIdentityProviderTest extends TestCase
{
    public function testEnterpriseOnboardingForcesRecentMicrosoftAuthentication(): void
    {
        $transaction = $this->transaction(OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING);

        $url = $this->provider()->getAuthUrl($transaction);
        parse_str($url->getQuery(), $query);

        self::assertSame('login', $query['prompt']);
        self::assertSame('300', $query['max_age']);
    }

    public function testRegularMicrosoftAuthenticationKeepsAccountSelection(): void
    {
        $transaction = $this->transaction(OAuthTransaction::INTENT_LOGIN);

        $url = $this->provider()->getAuthUrl($transaction);
        parse_str($url->getQuery(), $query);

        self::assertSame('select_account', $query['prompt']);
        self::assertArrayNotHasKey('max_age', $query);
        self::assertSame('openid profile email', $query['scope']);
        self::assertStringContainsString('/organizations/oauth2/v2.0/authorize', (string) $url);
    }

    public function testMicrosoftSupportsExplicitAccountLinking(): void
    {
        self::assertTrue($this->provider()->supportsAccountLinking());
    }

    private function provider(): MicrosoftSsoIdentityProvider
    {
        $identities = (new ReflectionClass(FederatedIdentityService::class))
            ->newInstanceWithoutConstructor();
        $helper = new IdentityProviderHelper(
            $identities,
            $this->createStub(ClientInterface::class),
            new UriFactory(),
            new RequestFactory(),
            new StreamFactory(),
            new OAuthRedirectUriPolicy('avatawork.lvh.me', true),
        );

        return new MicrosoftSsoIdentityProvider(
            $helper,
            $this->createStub(MicrosoftClientCredentialProviderInterface::class),
            (new ReflectionClass(MicrosoftOidcClaimsValidator::class))->newInstanceWithoutConstructor(),
            clientId: 'microsoft-client-id',
        );
    }

    private function transaction(string $intent): OAuthTransaction
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
        $challenge = rtrim(
            strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'),
            '=',
        );

        $workspaceId = $intent === OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING
            ? new Id()
            : null;
        $tenantId = $intent === OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING
            ? new MicrosoftTenantId('f61762c0-24c9-4a41-9af2-f43cc804897f')
            : null;

        return new OAuthTransaction(
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            'microsoft',
            $verifier,
            $challenge,
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            new DateTimeImmutable('+10 minutes'),
            $intent,
            expectedWorkspaceId: $workspaceId,
            expectedTenantId: $tenantId,
        );
    }
}

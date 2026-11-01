<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Firebase\JWT\JWT;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UriFactory;
use Microsoft\Application\Security\MicrosoftClientCredentialProviderInterface;
use Microsoft\Application\Security\MicrosoftOidcClaimsValidator;
use Microsoft\Application\Security\MicrosoftOidcMetadata;
use Microsoft\Application\Security\MicrosoftOidcMetadataProviderInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Infrastructure\Identity\MicrosoftSsoIdentityProvider;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\RequestHandlers\AuthCallbackRequestHandler;
use Psr\Http\Client\ClientInterface;
use ReflectionClass;
use Shared\Infrastructure\IpService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Infrastructure\SSO\FederatedIdentityService;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\OAuthRedirectUriPolicy;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OAuthTransactionStore;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftOnboardingCallbackWorkflowTest extends TestCase
{
    /** @dataProvider setupIntents */
    public function testCancelledSetupReturnsToWorkspaceAndCleansTransaction(string $intent): void
    {
        $fixture = $this->fixture($intent);
        $fixture['http']->expects(self::never())->method('sendRequest');

        $response = $fixture['handler']->handle($this->request($fixture, ['error' => 'access_denied']));

        self::assertSame('/app/workspace/microsoft?error=onboarding&reason=consent_cancelled', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
    }

    public static function setupIntents(): iterable
    {
        yield [OAuthTransaction::INTENT_WORKSPACE_MICROSOFT_SETUP];
        yield [OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING];
    }

    public function testEnterpriseOnboardingRejectsDifferentAvataworkSessionBeforeCodeExchange(): void
    {
        $fixture = $this->fixture(OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING);
        $fixture['http']->expects(self::never())->method('sendRequest');

        $response = $fixture['handler']->handle(
            $this->request($fixture, ['code' => 'code'])
                ->withAttribute(UserEntity::class, $this->user('other@example.test')),
        );

        self::assertSame('/app/workspace/microsoft?error=onboarding&reason=context_invalid', $response->getHeaderLine('Location'));
    }

    public function testSetupRejectsAnotherMicrosoftIdentityAlreadyBoundToOwner(): void
    {
        $fixture = $this->fixture();
        $fixture['identities']->method('findForWorkspaceConnectionAndUser')->willReturn(
            new MicrosoftWorkspaceIdentityEntity(
                $fixture['connection']->getWorkspace(), $fixture['connection'], $fixture['user'],
                new MicrosoftObjectId('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'),
            ),
        );
        $fixture['identities']->expects(self::never())->method('add');

        $response = $fixture['handler']->handle($this->request($fixture, ['code' => 'code']));

        self::assertSame('/app/workspace/microsoft?error=onboarding&reason=account_mismatch', $response->getHeaderLine('Location'));
    }

    public function testOwnerSetupAcceptsSignedTenantAndCreatesOneWorkspaceIdentity(): void
    {
        $fixture = $this->fixture();
        $fixture['identities']->expects(self::once())->method('add')
            ->with(self::callback(static fn(MicrosoftWorkspaceIdentityEntity $identity): bool =>
                $identity->getUser() === $fixture['user']
                && $identity->getTenantConnection() === $fixture['connection']
                && $identity->getObjectId()->value === 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'
            ));

        $response = $fixture['handler']->handle($this->request($fixture, ['code' => 'code']));

        self::assertSame('/app/workspace?microsoft=connected', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
    }

    private function fixture(string $intent = OAuthTransaction::INTENT_WORKSPACE_MICROSOFT_SETUP): array
    {
        $user = $this->user('owner@example.test');
        $workspace = $user->createWorkspace(new Name('Enterprise'));
        $tenant = new MicrosoftTenantId('11111111-1111-4111-8111-111111111111');
        $connection = new MicrosoftTenantConnectionEntity($workspace, $tenant);
        $connection->activate();
        $transaction = new OAuthTransaction(
            str_repeat('s', 43), 'microsoft', str_repeat('v', 86), str_repeat('c', 43),
            str_repeat('n', 43), str_repeat('b', 43), new DateTimeImmutable('+10 minutes'),
            $intent, $user->getId(), $workspace->getId(),
            $intent === OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING ? $tenant : null,
        );
        $transactions = $this->createMock(OAuthTransactionStore::class);
        $transactions->expects(self::once())->method('consume')->willReturn($transaction);
        $http = $this->createMock(ClientInterface::class);
        [$token, $metadata] = $this->signedToken($transaction, $tenant);
        $http->method('sendRequest')->willReturn(new JsonResponse(['id_token' => $token, 'access_token' => 'opaque-token']));
        $metadataProvider = $this->createStub(MicrosoftOidcMetadataProviderInterface::class);
        $metadataProvider->method('get')->willReturn($metadata);
        $helper = new IdentityProviderHelper(
            (new ReflectionClass(FederatedIdentityService::class))->newInstanceWithoutConstructor(),
            $http, new UriFactory(), new RequestFactory(), new StreamFactory(),
            new OAuthRedirectUriPolicy('app.example.test', true),
        );
        $clientCredentials = $this->createStub(MicrosoftClientCredentialProviderInterface::class);
        $clientCredentials->method('parameters')->willReturn(['client_assertion' => 'test-client-assertion']);
        $provider = new MicrosoftSsoIdentityProvider(
            $helper, $clientCredentials,
            new MicrosoftOidcClaimsValidator($metadataProvider),
            clientId: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        );
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->willReturn($provider);
        $workspaces = $this->createStub(WorkspaceRepositoryInterface::class);
        $workspaces->method('ofId')->willReturn($workspace);
        $connections = $this->createStub(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('findForWorkspaceAndTenant')->willReturn($connection);
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createStub(EntityRepository::class));
        $em->method('wrapInTransaction')->willReturnCallback(static fn(callable $callback) => $callback());
        $handler = new AuthCallbackRequestHandler(
            $factory, $transactions, $this->createStub(IpService::class),
            workspaceAccess: $this->createStub(WorkspaceAccessControl::class),
            workspaces: $workspaces, microsoftConnections: $connections, microsoftIdentities: $identities,
            entityManager: $em, microsoftGraphEnabled: true,
            microsoftSsoClientId: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            microsoftDelegatedClientId: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            microsoftServiceClientId: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
        );
        return compact('handler', 'transaction', 'user', 'connection', 'identities', 'http');
    }

    private function request(array $fixture, array $query): ServerRequest
    {
        $transaction = $fixture['transaction'];
        return (new ServerRequest())->withAttribute('provider', 'microsoft')
            ->withQueryParams(['state' => $transaction->state] + $query)
            ->withCookieParams([
                (string) env('COOKIE_PREFIX', '') . OAuthTransactionCookie::nameForState($transaction->state)
                    => $transaction->browserBinding,
            ])->withAttribute(UserEntity::class, $fixture['user']);
    }

    private function signedToken(OAuthTransaction $transaction, MicrosoftTenantId $tenant): array
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $localConfig = dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf';
        if (is_file($localConfig)) {
            $options['config'] = $localConfig;
        }
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privatePem, null, $options));
        $details = openssl_pkey_get_details($key);
        $claims = [
            'ver' => '2.0', 'iss' => 'https://login.microsoftonline.com/' . $tenant->value . '/v2.0',
            'aud' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'tid' => $tenant->value,
            'oid' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 'nonce' => $transaction->nonce,
            'roles' => ['Avatawork.TenantAdmin'], 'iat' => time(), 'exp' => time() + 3600,
        ];
        $b64 = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        return [JWT::encode($claims, $privatePem, 'RS256', 'fixture-key'), new MicrosoftOidcMetadata(
            'https://login.microsoftonline.com/{tenantid}/v2.0',
            ['keys' => [[
                'kty' => 'RSA', 'kid' => 'fixture-key', 'alg' => 'RS256', 'use' => 'sig',
                'issuer' => 'https://login.microsoftonline.com/{tenantid}/v2.0',
                'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
            ]]],
        )];
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Test'), new LastName('User'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Firebase\JWT\JWT;
use Laminas\Diactoros\ServerRequest;
use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Application\Graph\MicrosoftTokenResult;
use Microsoft\Application\Security\MicrosoftOidcClaimsValidator;
use Microsoft\Application\Security\MicrosoftOidcMetadata;
use Microsoft\Application\Security\MicrosoftOidcMetadataProviderInterface;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphScopeSet;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\MicrosoftDelegatedGraphCallbackRequestHandler;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OAuthTransactionStore;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftDelegatedOAuthWorkflowTest extends TestCase
{
    public function testCancelledConsentConsumesTransactionAndClearsCookieWithoutCallingMicrosoft(): void
    {
        $fixture = $this->fixture();
        $fixture['endpoint']->expects(self::never())->method('exchangeDelegatedCode');
        $fixture['vault']->expects(self::never())->method('store');

        $response = $fixture['handler']->handle(
            $this->request($fixture, ['error' => 'access_denied', 'error_description' => 'private provider detail']),
        );

        self::assertSame('/app/workspace/microsoft?error=consent_cancelled', $response->getHeaderLine('Location'));
        $this->assertCookieCleared($response->getHeaderLine('Set-Cookie'));
        self::assertStringNotContainsString('private provider detail', $response->getHeaderLine('Location'));
    }

    public function testLostAvataworkSessionStillConsumesTransactionAndClearsCookie(): void
    {
        $fixture = $this->fixture();
        $fixture['endpoint']->expects(self::never())->method('exchangeDelegatedCode');
        $response = $fixture['handler']->handle(
            $this->request($fixture, ['code' => 'code'])->withoutAttribute(UserEntity::class),
        );

        self::assertSame('/app/chat?microsoft=error&reason=connection_expired', $response->getHeaderLine('Location'));
        $this->assertCookieCleared($response->getHeaderLine('Set-Cookie'));
    }

    public function testRemovedWorkspaceMemberCannotExchangeCodeOrStoreCredentials(): void
    {
        $fixture = $this->fixture();
        $fixture['access']->expects(self::once())->method('denyUnlessGranted')
            ->with(Permission::WORKSPACE_READ, $fixture['user'], $fixture['connection']->getWorkspace())
            ->willThrowException(new NotFoundException());
        $fixture['endpoint']->expects(self::never())->method('exchangeDelegatedCode');
        $fixture['identities']->expects(self::never())->method('add');
        $fixture['vault']->expects(self::never())->method('store');

        $response = $fixture['handler']->handle($this->request($fixture, ['code' => 'code']));

        self::assertStringContainsString('error=', $response->getHeaderLine('Location'));
        $this->assertCookieCleared($response->getHeaderLine('Set-Cookie'));
    }

    public function testChangedAvataworkAccountCannotAttachMicrosoftCredentials(): void
    {
        $fixture = $this->fixture();
        $fixture['endpoint']->expects(self::never())->method('exchangeDelegatedCode');
        $response = $fixture['handler']->handle(
            $this->request($fixture, ['code' => 'code'])->withAttribute(UserEntity::class, $this->user('other@example.test')),
        );

        self::assertSame('/app/chat?microsoft=error&reason=account_mismatch', $response->getHeaderLine('Location'));
    }

    public function testValidatedConsentStoresIdentityAndCredentialInOneTransaction(): void
    {
        $fixture = $this->fixture(['https://graph.microsoft.com/Sites.Selected', 'openid', 'profile']);
        $fixture['endpoint']->expects(self::once())->method('exchangeDelegatedCode')
            ->with(
                $fixture['connection']->getTenantId(),
                $fixture['connection']->getDelegatedClientId(),
                'client-assertion',
                'authorization-code',
                $fixture['transaction']->codeVerifier,
                'https://app.example.test/microsoft/graph/callback',
                self::isInstanceOf(GraphScopeSet::class),
            )->willReturn($fixture['tokens']);
        $inTransaction = false;
        $fixture['em']->expects(self::once())->method('wrapInTransaction')
            ->willReturnCallback(static function (callable $callback) use (&$inTransaction): void {
                $inTransaction = true;
                $callback();
                $inTransaction = false;
            });
        $fixture['identities']->expects(self::once())->method('add')
            ->willReturnCallback(static function () use (&$inTransaction): void {
                self::assertTrue($inTransaction, 'The identity must not persist before all consent checks succeed.');
            });
        $fixture['credentials']->expects(self::once())->method('add');
        $fixture['vault']->expects(self::once())->method('store')
            ->with(self::isInstanceOf(DelegatedCredentialEntity::class), 'refresh-token');
        $fixture['em']->expects(self::once())->method('flush');

        $response = $fixture['handler']->handle($this->request($fixture, ['code' => 'authorization-code']));

        self::assertSame('/app/workspace/microsoft?microsoft=connected', $response->getHeaderLine('Location'));
        $this->assertCookieCleared($response->getHeaderLine('Set-Cookie'));
    }

    /** @dataProvider excessiveScopes */
    public function testUnexpectedPermissionsCannotPersistIdentityOrCredentials(string $scope): void
    {
        $fixture = $this->fixture(['Sites.Selected', $scope]);
        $fixture['endpoint']->method('exchangeDelegatedCode')->willReturn($fixture['tokens']);
        $fixture['identities']->expects(self::never())->method('add');
        $fixture['credentials']->expects(self::never())->method('add');
        $fixture['vault']->expects(self::never())->method('store');
        $fixture['em']->expects(self::never())->method('flush');

        $response = $fixture['handler']->handle($this->request($fixture, ['code' => 'code']));

        self::assertSame('/app/workspace/microsoft?error=permissions_invalid', $response->getHeaderLine('Location'));
    }

    public function testMemberReturnsToChatAfterSuccessfulPersonalConsent(): void
    {
        $fixture = $this->fixture(member: true);
        $fixture['endpoint']->method('exchangeDelegatedCode')->willReturn($fixture['tokens']);
        $fixture['em']->method('wrapInTransaction')->willReturnCallback(static fn(callable $callback) => $callback());
        $fixture['identities']->expects(self::once())->method('add');
        $fixture['vault']->expects(self::once())->method('store');

        $response = $fixture['handler']->handle($this->request($fixture, ['code' => 'code']));

        self::assertSame('/app/chat?microsoft=connected', $response->getHeaderLine('Location'));
        $this->assertCookieCleared($response->getHeaderLine('Set-Cookie'));
    }

    public function testMemberReturnsToChatAfterConsentError(): void
    {
        $fixture = $this->fixture(member: true);
        $fixture['endpoint']->expects(self::never())->method('exchangeDelegatedCode');

        $response = $fixture['handler']->handle($this->request($fixture, ['error' => 'access_denied']));

        self::assertSame('/app/chat?microsoft=error&reason=consent_cancelled', $response->getHeaderLine('Location'));
        $this->assertCookieCleared($response->getHeaderLine('Set-Cookie'));
    }

    public static function excessiveScopes(): iterable
    {
        yield ['Sites.FullControl.All'];
        yield ['Files.ReadWrite'];
        yield ['https://graph.microsoft.com/Sites.Read.All'];
    }

    private function fixture(array $scopes = ['Sites.Selected'], bool $member = false): array
    {
        $user = $this->user('owner@example.test');
        $workspace = $user->createWorkspace(new Name('Enterprise'));
        if ($member) {
            $user = $this->user('member@example.test');
            $workspace->addUser($user);
        }
        $tenant = new MicrosoftTenantId('11111111-1111-4111-8111-111111111111');
        $connection = new MicrosoftTenantConnectionEntity($workspace, $tenant);
        $connection->activate();
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $transaction = new OAuthTransaction(
            str_repeat('s', 43), 'microsoft_graph', str_repeat('v', 86), str_repeat('c', 43),
            str_repeat('n', 43), str_repeat('b', 43), new DateTimeImmutable('+10 minutes'),
            OAuthTransaction::INTENT_GRAPH_CONNECT, $user->getId(), $workspace->getId(), $tenant,
        );
        $transactions = $this->createMock(OAuthTransactionStore::class);
        $transactions->expects(self::once())->method('consume')
            ->with($transaction->state, 'microsoft_graph', $transaction->browserBinding)
            ->willReturn($transaction);
        $connections = $this->createStub(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('findForWorkspaceAndTenant')->willReturn($connection);
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $endpoint = $this->createMock(MicrosoftTokenEndpointInterface::class);
        $assertions = $this->createStub(GraphClientAssertionProviderInterface::class);
        $assertions->method('assertionFor')->willReturn('client-assertion');
        $vault = $this->createMock(TokenVaultInterface::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createStub(EntityRepository::class));
        $access = $this->createMock(WorkspaceAccessControl::class);
        [$idToken, $metadata] = $this->signedToken($transaction, $connection);
        $metadataProvider = $this->createStub(MicrosoftOidcMetadataProviderInterface::class);
        $metadataProvider->method('get')->willReturn($metadata);
        $tokens = new MicrosoftTokenResult('opaque-access-token', 'refresh-token', new DateTimeImmutable('+1 hour'), $scopes, $idToken);
        $handler = new MicrosoftDelegatedGraphCallbackRequestHandler(
            $transactions, $connections, $identities, $credentials, $endpoint, $assertions,
            new MicrosoftOidcClaimsValidator($metadataProvider), $vault, $em, $access,
            redirectUri: 'https://app.example.test/microsoft/graph/callback',
        );
        return compact('handler', 'transaction', 'user', 'connection', 'endpoint', 'identities', 'credentials', 'vault', 'em', 'access', 'tokens');
    }

    private function request(array $fixture, array $query): ServerRequest
    {
        $transaction = $fixture['transaction'];
        return (new ServerRequest())
            ->withQueryParams(['state' => $transaction->state] + $query)
            ->withCookieParams([
                (string) env('COOKIE_PREFIX', '') . OAuthTransactionCookie::nameForState($transaction->state)
                    => $transaction->browserBinding,
            ])->withAttribute(UserEntity::class, $fixture['user']);
    }

    private function signedToken(OAuthTransaction $transaction, MicrosoftTenantConnectionEntity $connection): array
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
            'ver' => '2.0', 'iss' => 'https://login.microsoftonline.com/' . $connection->getTenantId()->value . '/v2.0',
            'aud' => $connection->getDelegatedClientId()->value, 'tid' => $connection->getTenantId()->value,
            'oid' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 'nonce' => $transaction->nonce,
            'iat' => time(), 'exp' => time() + 3600,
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

    private function assertCookieCleared(string $header): void
    {
        self::assertStringContainsString('oauth_tx_', $header);
        self::assertStringContainsString('Max-Age=0', $header);
        self::assertStringContainsString('Path=/microsoft/graph/callback', $header);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Application\Graph\MicrosoftTokenResult;
use Microsoft\Application\Security\SensitiveTokenLease;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Infrastructure\Graph\HybridGraphAccessTokenProvider;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class HybridGraphAccessTokenProviderTest extends TestCase
{
    public function testServiceTokenOutageRemainsRetryableAndCanRecover(): void
    {
        $fixture = $this->fixture(GraphAccessMode::SERVICE);
        $calls = 0;
        $fixture['endpoint']->expects(self::exactly(2))->method('acquireApplication')
            ->willReturnCallback(function () use (&$calls) {
                if (++$calls === 1) {
                    throw new \Microsoft\Application\Graph\MicrosoftTokenEndpointException('TOKEN_ENDPOINT_UNAVAILABLE');
                }
                return $this->token([]);
            });
        try {
            $fixture['provider']->tokenFor($fixture['context']);
            self::fail('The outage must be reported.');
        } catch (GraphClientException $error) {
            self::assertSame('TOKEN_ENDPOINT_UNAVAILABLE', $error->publicCode);
            self::assertSame(503, $error->httpStatus);
        }
        self::assertInstanceOf(SensitiveTokenLease::class, $fixture['provider']->tokenFor($fixture['context']));
    }

    public function testOpaqueServiceTokenIsAcceptedAndReusedWhileConnectionRemainsAuthorized(): void
    {
        $fixture = $this->fixture(GraphAccessMode::SERVICE);
        $fixture['endpoint']->expects(self::once())->method('acquireApplication')->willReturn($this->token([]));

        for ($attempt = 0; $attempt < 2; $attempt++) {
            self::assertSame('opaque-Microsoft-Graph-token', $fixture['provider']->tokenFor($fixture['context'])->use(static fn(string $token) => $token));
        }
    }

    public function testOpaqueDelegatedTokenAndQualifiedScopeAreAcceptedAndCached(): void
    {
        $fixture = $this->fixture(GraphAccessMode::DELEGATED);
        $fixture['endpoint']->expects(self::once())->method('refreshDelegated')
            ->willReturn($this->token(['https://graph.microsoft.com/Sites.Selected', 'openid', 'profile']));

        for ($attempt = 0; $attempt < 2; $attempt++) {
            self::assertSame('opaque-Microsoft-Graph-token', $fixture['provider']->tokenFor($fixture['context'])->use(static fn(string $token) => $token));
        }
    }

    /** @dataProvider revokedObjects */
    public function testCachedTokenCannotBypassRevocation(string $object, string $expectedCode): void
    {
        $fixture = $this->fixture(GraphAccessMode::DELEGATED);
        $fixture['endpoint']->expects(self::once())->method('refreshDelegated')->willReturn($this->token());
        $fixture['provider']->tokenFor($fixture['context']);
        $fixture[$object]->revoke();

        try {
            $fixture['provider']->tokenFor($fixture['context']);
            self::fail('A cached token must not survive revocation.');
        } catch (GraphClientException $error) {
            self::assertSame($expectedCode, $error->publicCode);
        }
    }

    public static function revokedObjects(): iterable
    {
        yield ['connection', 'GRAPH_CONNECTION_UNAVAILABLE'];
        yield ['identity', 'GRAPH_IDENTITY_UNAVAILABLE'];
        yield ['credential', 'REAUTH_REQUIRED'];
    }

    public function testReconfiguredApplicationCannotUseAnOldCachedToken(): void
    {
        $fixture = $this->fixture(GraphAccessMode::SERVICE);
        $fixture['endpoint']->expects(self::once())->method('acquireApplication')->willReturn($this->token([]));
        $fixture['provider']->tokenFor($fixture['context']);
        $fixture['connection']->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'),
        );

        try {
            $fixture['provider']->tokenFor($fixture['context']);
            self::fail('Old application configuration must not use cached access.');
        } catch (GraphClientException $error) {
            self::assertSame('GRAPH_APPLICATION_MISMATCH', $error->publicCode);
        }
    }

    public function testUnexpectedPermissionOnRefreshDestroysConsentWithoutRotatingIt(): void
    {
        $fixture = $this->fixture(GraphAccessMode::DELEGATED);
        $fixture['endpoint']->method('refreshDelegated')
            ->willReturn($this->token(['Sites.Selected', 'Sites.FullControl.All']));
        $fixture['vault']->expects(self::once())->method('destroy');
        $fixture['vault']->expects(self::never())->method('rotate');

        try {
            $fixture['provider']->tokenFor($fixture['context']);
            self::fail('Unexpected permissions must require new consent.');
        } catch (GraphClientException $error) {
            self::assertSame('GRAPH_SCOPE_INSUFFICIENT', $error->publicCode);
            self::assertFalse($fixture['credential']->isUsable());
        }
    }

    private function fixture(GraphAccessMode $mode): array
    {
        $user = new UserEntity(new Email('person@example.test'), new FirstName('Test'), new LastName('User'));
        $workspace = $user->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity(
            $workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
        );
        $connection->activate();
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $identity = new MicrosoftWorkspaceIdentityEntity(
            $workspace, $connection, $user, new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );
        $credential = new DelegatedCredentialEntity($workspace, $connection, $identity, $connection->getDelegatedClientId());
        $context = new GraphSecurityContext(
            $workspace->getId(), $connection->getId(), $connection->getTenantId(),
            $mode === GraphAccessMode::SERVICE ? $connection->getServiceClientId() : $connection->getDelegatedClientId(),
            $mode, 'sharepoint.read', $mode === GraphAccessMode::DELEGATED ? $identity->getObjectId() : null,
        );
        $connections = $this->createStub(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('findForWorkspaceAndId')->willReturn($connection);
        $identities = $this->createStub(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndObject')->willReturn($identity);
        $credentials = $this->createStub(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturn($credential);
        $vault = $this->createMock(TokenVaultInterface::class);
        $vault->method('retrieveForUse')->willReturnCallback(static fn() => new SensitiveTokenLease('refresh-token'));
        $endpoint = $this->createMock(MicrosoftTokenEndpointInterface::class);
        $assertions = $this->createStub(GraphClientAssertionProviderInterface::class);
        $assertions->method('assertionFor')->willReturn('client-assertion');
        $provider = new HybridGraphAccessTokenProvider(
            $connections, $identities, $credentials, $vault, $endpoint, $assertions,
            $this->createStub(EntityManagerInterface::class),
        );
        return compact('provider', 'context', 'connection', 'identity', 'credential', 'vault', 'endpoint');
    }

    private function token(array $scopes = ['Sites.Selected']): MicrosoftTokenResult
    {
        return new MicrosoftTokenResult('opaque-Microsoft-Graph-token', null, new DateTimeImmutable('+1 hour'), $scopes);
    }
}

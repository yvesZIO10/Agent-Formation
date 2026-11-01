<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Graph\GraphAccessTokenProviderInterface;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphCircuitBreakerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\GraphUnknownOutcomeException;
use Microsoft\Application\Security\SensitiveTokenLease;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Infrastructure\Graph\GraphDelayInterface;
use Microsoft\Infrastructure\Graph\GraphJitterInterface;
use Microsoft\Infrastructure\Graph\GraphTransportException;
use Microsoft\Infrastructure\Graph\GraphTransportInterface;
use Microsoft\Infrastructure\Graph\GraphTransportRequest;
use Microsoft\Infrastructure\Graph\GraphTransportResponse;
use Microsoft\Infrastructure\Graph\GraphUrlPolicy;
use Microsoft\Infrastructure\Graph\InMemoryGraphCircuitBreaker;
use Microsoft\Infrastructure\Graph\ResilientGraphClient;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;

final class MicrosoftGraphClientTest extends TestCase
{
    public function testTemporaryTokenFailureRetriesBeforeSendingGraphRequest(): void
    {
        $tokens = $this->createMock(GraphAccessTokenProviderInterface::class);
        $calls = 0;
        $tokens->expects(self::exactly(2))->method('tokenFor')->willReturnCallback(static function () use (&$calls): SensitiveTokenLease {
            if (++$calls === 1) {
                throw new GraphClientException('TOKEN_ENDPOINT_UNAVAILABLE', 'temporary', 503);
            }
            return new SensitiveTokenLease('test-token');
        });
        $transport = $this->createMock(GraphTransportInterface::class);
        $transport->expects(self::once())->method('send')->willReturn(new GraphTransportResponse(200, [], '{}'));
        $gate = $this->createMock(GraphCapabilityGateInterface::class);
        $gate->expects(self::exactly(2))->method('assertAllowed');
        self::assertSame(200, $this->client($transport, $gate, tokens: $tokens)->request($this->context(), GraphCapability::BROWSE, new GraphRequest('GET', '/v1.0/sites/root'))->status);
    }

    public function testRevokedAuthorizationIsNotRetriedOrSentToGraph(): void
    {
        $tokens = $this->createMock(GraphAccessTokenProviderInterface::class);
        $tokens->expects(self::once())->method('tokenFor')->willThrowException(new GraphClientException('REAUTH_REQUIRED', 'renew authorization'));
        $transport = $this->createMock(GraphTransportInterface::class);
        $transport->expects(self::never())->method('send');
        $this->expectException(GraphClientException::class);
        $this->client($transport, tokens: $tokens)->request($this->context(), GraphCapability::BROWSE, new GraphRequest('GET', '/v1.0/sites/root'));
    }
    public function testPaginationIsBoundedAndAggregatesAllowedNextLinks(): void
    {
        $transport = $this->transport([
            new GraphTransportResponse(200, [], json_encode([
                'value' => [['id' => 'one']],
                '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/sites?cursor=2',
            ], JSON_THROW_ON_ERROR)),
            new GraphTransportResponse(200, [], json_encode([
                'value' => [['id' => 'two']],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = $this->client($transport);

        self::assertSame(
            [['id' => 'one'], ['id' => 'two']],
            $client->paginate(
                $this->context(),
                GraphCapability::BROWSE,
                new GraphRequest('GET', '/v1.0/sites?search=*'),
                2,
                10,
            ),
        );
    }

    public function testMaliciousNextLinkIsRejectedBeforeSecondTransportCall(): void
    {
        $transport = $this->transport([
            new GraphTransportResponse(200, [], json_encode([
                'value' => [],
                '@odata.nextLink' => 'https://attacker.invalid/steal',
            ], JSON_THROW_ON_ERROR)),
        ]);

        $this->expectException(GraphClientException::class);
        $this->client($transport)->paginate(
            $this->context(),
            GraphCapability::BROWSE,
            new GraphRequest('GET', '/v1.0/sites?search=*'),
        );
    }

    public function testRetryAfterIsHonoredAndCapabilityIsRecheckedBeforeRetry(): void
    {
        $transport = $this->transport([
            new GraphTransportResponse(429, ['retry-after' => '2'], '{}'),
            new GraphTransportResponse(200, [], '{}'),
        ]);
        $gate = new class implements GraphCapabilityGateInterface {
            public int $checks = 0;
            public function assertAllowed(GraphSecurityContext $context, GraphCapability $capability): void
            {
                $this->checks++;
            }
        };
        $delay = new class implements GraphDelayInterface {
            /** @var list<int> */
            public array $waits = [];
            public function waitMilliseconds(int $milliseconds): void
            {
                $this->waits[] = $milliseconds;
            }
        };
        $client = $this->client($transport, $gate, $delay);
        self::assertSame(200, $client->request(
            $this->context(),
            GraphCapability::BROWSE,
            new GraphRequest('GET', '/v1.0/sites/root'),
        )->status);
        self::assertSame(2, $gate->checks);
        self::assertSame([2000], $delay->waits);
    }

    public function testUnsafeInterruptedWriteIsNotRetriedAndBecomesUnknownOutcome(): void
    {
        $transport = new class implements GraphTransportInterface {
            public int $calls = 0;
            public function send(GraphTransportRequest $request): GraphTransportResponse
            {
                $this->calls++;
                throw new GraphTransportException(true);
            }
        };
        try {
            $this->client($transport)->request(
                $this->context(),
                GraphCapability::WRITE,
                new GraphRequest('POST', '/v1.0/sites/root/drive/root/children', '{}'),
            );
            self::fail('Unknown outcome was expected.');
        } catch (GraphUnknownOutcomeException) {
            self::assertSame(1, $transport->calls);
        }
    }

    public function testCircuitBreakerIsPartitionedByTenant(): void
    {
        $breaker = new InMemoryGraphCircuitBreaker(1, 60);
        $tenantA = $this->context('11111111-1111-4111-8111-111111111111');
        $tenantB = $this->context('22222222-2222-4222-8222-222222222222');
        $breaker->recordFailure($tenantA);
        try {
            $breaker->assertClosed($tenantA);
            self::fail('Tenant A circuit should be open.');
        } catch (GraphClientException) {
            $breaker->assertClosed($tenantB);
            self::assertTrue(true);
        }
    }

    public function testTransportDebugInformationRedactsAuthorizationAndBody(): void
    {
        $request = new GraphTransportRequest(
            'POST',
            'https://graph.microsoft.com/v1.0/sites/root',
            ['Authorization' => 'Bearer super-secret'],
            'private filename',
            5,
            30,
        );
        $dump = print_r($request, true);
        self::assertStringNotContainsString('super-secret', $dump);
        self::assertStringNotContainsString('private filename', $dump);
    }

    /** @param list<GraphTransportResponse> $responses */
    private function transport(array $responses): GraphTransportInterface
    {
        return new class ($responses) implements GraphTransportInterface {
            /** @param list<GraphTransportResponse> $responses */
            public function __construct(private array $responses)
            {
            }
            public function send(GraphTransportRequest $request): GraphTransportResponse
            {
                return array_shift($this->responses) ?? throw new \RuntimeException('Unexpected request.');
            }
        };
    }

    private function client(
        GraphTransportInterface $transport,
        ?GraphCapabilityGateInterface $gate = null,
        ?GraphDelayInterface $delay = null,
        ?GraphAccessTokenProviderInterface $tokens = null,
    ): ResilientGraphClient {
        $tokens ??= new class implements GraphAccessTokenProviderInterface {
            public function tokenFor(GraphSecurityContext $context): SensitiveTokenLease
            {
                return new SensitiveTokenLease('secret-access-token');
            }
            public function invalidate(GraphSecurityContext $context): void
            {
            }
        };
        $gate ??= new class implements GraphCapabilityGateInterface {
            public function assertAllowed(GraphSecurityContext $context, GraphCapability $capability): void
            {
            }
        };
        $breaker = new class implements GraphCircuitBreakerInterface {
            public function assertClosed(GraphSecurityContext $context): void
            {
            }
            public function recordSuccess(GraphSecurityContext $context): void
            {
            }
            public function recordFailure(GraphSecurityContext $context): void
            {
            }
        };
        $delay ??= new class implements GraphDelayInterface {
            public function waitMilliseconds(int $milliseconds): void
            {
            }
        };
        $jitter = new class implements GraphJitterInterface {
            public function milliseconds(int $maximum): int
            {
                return 0;
            }
        };

        return new ResilientGraphClient(
            $transport,
            $tokens,
            $gate,
            $breaker,
            $delay,
            $jitter,
            new GraphUrlPolicy(),
        );
    }

    private function context(
        string $tenant = '11111111-1111-4111-8111-111111111111',
    ): GraphSecurityContext {
        return new GraphSecurityContext(
            new Id('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new Id('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftTenantId($tenant),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
            GraphAccessMode::DELEGATED,
            'browse',
            new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );
    }
}

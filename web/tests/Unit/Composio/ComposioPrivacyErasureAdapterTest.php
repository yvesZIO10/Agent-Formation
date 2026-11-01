<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioAccounts;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Privacy\ComposioPrivacyErasureAdapter;
use InvalidArgumentException;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Built on a real ComposioClient with a fake transport rather than a doubled
 * client: the status-to-exception mapping this adapter branches on is the
 * client's, and testing it through a double would only assert the double.
 */
final class ComposioPrivacyErasureAdapterTest extends TestCase
{
    private const SUBJECT = '018f2c11-0000-7000-8000-000000000000';

    public function testItIsSkippedWhenComposioIsNotConfigured(): void
    {
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(200, apiKey: null),
            $this->repository([]),
        );

        $this->assertSame('composio', $adapter->systemKey());
        $this->assertFalse($adapter->isReady());
    }

    public function testItIsReadyOnceAKeyIsConfigured(): void
    {
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(200),
            $this->repository([]),
        );

        $this->assertTrue($adapter->isReady());
    }

    public function testEveryConnectedAccountIsRevokedAtComposio(): void
    {
        $seen = [];
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(200, seen: $seen),
            $this->repository([
                $this->connection('gmail', 'ca_gmail'),
                $this->connection('github', 'ca_github'),
            ]),
        );

        $adapter->erase(self::SUBJECT);

        $this->assertSame(
            [
                'DELETE https://backend.composio.dev/api/v3.1/connected_accounts/ca_gmail',
                'DELETE https://backend.composio.dev/api/v3.1/connected_accounts/ca_github',
            ],
            $seen,
        );
    }

    /** An authorization abandoned halfway created nothing to revoke. */
    public function testAConnectionThatNeverCompletedIsNotCalled(): void
    {
        $seen = [];
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(200, seen: $seen),
            $this->repository([$this->connection('slack', null)]),
        );

        $adapter->erase(self::SUBJECT);

        $this->assertSame([], $seen);
    }

    /** Erasure is retried, so a second pass must not fail on what is gone. */
    public function testAnAlreadyRemovedAccountIsAccepted(): void
    {
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(404),
            $this->repository([$this->connection('gmail', 'ca_gmail')]),
        );

        $adapter->erase(self::SUBJECT);

        $this->addToAssertionCount(1);
    }

    /**
     * The whole point of the adapter: never report an account as erased while
     * a credential is still live at Composio.
     */
    public function testAFailedRevocationStopsTheErasure(): void
    {
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(500),
            $this->repository([$this->connection('gmail', 'ca_gmail')]),
        );

        $this->expectException(RuntimeException::class);
        $adapter->erase(self::SUBJECT);
    }

    public function testALostAuthorizationAlsoStopsTheErasure(): void
    {
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(401),
            $this->repository([$this->connection('gmail', 'ca_gmail')]),
        );

        $this->expectException(RuntimeException::class);
        $adapter->erase(self::SUBJECT);
    }

    public function testAMalformedSubjectReferenceIsRefused(): void
    {
        $adapter = new ComposioPrivacyErasureAdapter(
            $this->client(200),
            $this->repository([]),
        );

        $this->expectException(InvalidArgumentException::class);
        $adapter->erase('not-a-user-id');
    }

    /** @param list<string> $seen */
    private function client(
        int $status,
        ?string $apiKey = 'secret-key',
        array &$seen = [],
    ): ComposioAccounts {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$seen, $status): ResponseInterface {
                $seen[] = $request->getMethod() . ' ' . $request->getUri();

                return new Response('php://memory', $status);
            }
        );

        return new ComposioAccounts(new ComposioClient(
            $transport,
            new RequestFactory(),
            new StreamFactory(),
            $apiKey,
        ));
    }

    /** @param list<ComposioConnectionEntity> $connections */
    private function repository(array $connections): ComposioConnectionRepositoryInterface
    {
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repository->method('listForSubject')->willReturn($connections);

        return $repository;
    }

    private function connection(string $toolkit, ?string $accountId): ComposioConnectionEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasUser')->willReturn(true);

        $connection = new ComposioConnectionEntity(
            $workspace,
            $this->createMock(UserEntity::class),
            $toolkit,
        );

        if ($accountId !== null) {
            $connection->activate($accountId);
        }

        return $connection;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Services\ManagedRagReconciliationService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Rag\Infrastructure\Pinecone\PersistentPineconeCircuitBreaker;
use Rag\Infrastructure\Pinecone\PineconeClientException;
use Rag\Infrastructure\Pinecone\PineconeMultipartFile;
use Rag\Infrastructure\Pinecone\PineconeTransportRequest;
use Rag\Infrastructure\Pinecone\PineconeTransportResponse;
use Rag\Infrastructure\Pinecone\ResilientPineconeClient;
use Tests\Support\RecordingPineconeDelay;
use Tests\Support\RecordingPineconeTransport;
use Tests\Support\TestPineconeCredentials;
use Tests\Support\ZeroPineconeJitter;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

/**
 * 30/09: one 403 on a single upload turned the workspace connection DEGRADED,
 * which hid AX BRAIN and stopped sync for 38 h, since nothing called Pinecone
 * again to clear it.
 */
final class PineconeOutageContainmentTest extends TestCase
{
    private string|false $previousEnabled = false;

    protected function setUp(): void
    {
        $this->previousEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        putenv('PINECONE_GLOBAL_ENABLED=true');
    }

    protected function tearDown(): void
    {
        putenv($this->previousEnabled === false ? 'PINECONE_GLOBAL_ENABLED' : 'PINECONE_GLOBAL_ENABLED=' . $this->previousEnabled);
    }

    public function testARefusedUploadFailsThatDocumentButNotTheWorkspace(): void
    {
        $connection = $this->connection();
        $client = $this->client($connection, [
            new PineconeTransportResponse(403, [], '{}'),
            new PineconeTransportResponse(403, [], '{}'),
        ]);

        try {
            $client->send($connection->getWorkspace()->getId(), new PineconeTransportRequest(
                'PUT',
                'https://prod-1-data.ke.pinecone.io/assistant/files/a/f',
                [],
                multipartFile: new PineconeMultipartFile('/tmp/f.txt', 'f.txt', []),
            ));
            self::fail('The upload must still fail.');
        } catch (PineconeClientException $error) {
            self::assertSame('PINECONE_PERMISSION_DENIED', $error->safeCode);
        }
        self::assertNotSame(RagConnectionStatus::DEGRADED, $connection->getStatus());

        // A refusal on a workspace-wide call still stops the workspace.
        $this->expectException(PineconeClientException::class);
        try {
            $client->send($connection->getWorkspace()->getId(), new PineconeTransportRequest('GET', 'https://prod-1-data.ke.pinecone.io/assistant/operations/a', []));
        } finally {
            self::assertSame(RagConnectionStatus::DEGRADED, $connection->getStatus());
        }
    }

    public function testTheMonthlyContextQuotaIsNamedAndNotRetriedLikeABurst(): void
    {
        // 02/10: the plan's 500 000 context tokens were used up in two days,
        // and the chat said "no reliable source" behind retries.
        $connection = $this->connection();
        $client = $this->client($connection, [
            new PineconeTransportResponse(429, [], 'You\'ve reached the context token limit (500000 tokens) for the current month across your organization. To increase your limit, upgrade your plan.'),
        ]);

        try {
            $client->send($connection->getWorkspace()->getId(), new PineconeTransportRequest(
                'POST', 'https://prod-1-data.ke.pinecone.io/assistant/chat/a/context', [], '{}', retrySafe: true,
            ));
            self::fail('A reached quota must fail.');
        } catch (PineconeClientException $error) {
            self::assertSame('PINECONE_QUOTA_REACHED', $error->safeCode);
        }
        // One call, no retry; the admin sees the cause.
        self::assertSame(RagConnectionStatus::DEGRADED, $connection->getStatus());
        self::assertSame('PINECONE_QUOTA_REACHED', $connection->getErrorCode());
    }

    public function testReconciliationProbesOnlyADegradedConnection(): void
    {
        $degraded = $this->connection();
        $degraded->recordFailure('PINECONE_PERMISSION_DENIED');
        $healthy = $this->connection();
        $healthy->markReady();

        $provider = $this->createMock(ManagedRagProviderInterface::class);
        $provider->expects(self::once())->method('listOperations')
            ->willReturnCallback(static function () use ($degraded): array {
                $degraded->markReady(); // what the circuit breaker does on a 2xx

                return [];
            });
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('listEnabledAfter')->willReturn([$degraded, $healthy]);
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('findForWorkspace')->willReturnCallback(
            static fn () => new RagAssistantBindingEntity($degraded, 'probe-assistant', 'https://prod-1-data.ke.pinecone.io'),
        );
        $operations = $this->createMock(RagRemoteOperationRepositoryInterface::class);
        $operations->method('findDueForWorkspace')->willReturn([]);

        (new ManagedRagReconciliationService(
            $provider,
            $connections,
            $operations,
            $this->createMock(RagUsageMetricRepositoryInterface::class),
            new OpaqueRagReferenceService(),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(RagMaintenanceCursorRepositoryInterface::class),
            $assistants,
        ))->reconcileAll();

        self::assertSame(RagConnectionStatus::READY, $degraded->getStatus());
    }

    private function connection(): RagWorkspaceConnectionEntity
    {
        $owner = new UserEntity(new Email('outage@example.test'), new FirstName('Outage'), new LastName('Test'));
        $connection = new RagWorkspaceConnectionEntity($owner->createWorkspace(new Name('Outage')));
        $connection->configure(true, ['context_api' => true]);

        return $connection;
    }

    /** @param list<PineconeTransportResponse> $responses */
    private function client(RagWorkspaceConnectionEntity $connection, array $responses): ResilientPineconeClient
    {
        $repository = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $repository->method('findForWorkspace')->willReturn($connection);

        return new ResilientPineconeClient(
            new RecordingPineconeTransport($responses),
            new TestPineconeCredentials(),
            new PersistentPineconeCircuitBreaker($repository),
            new RecordingPineconeDelay(),
            new ZeroPineconeJitter(),
        );
    }
}

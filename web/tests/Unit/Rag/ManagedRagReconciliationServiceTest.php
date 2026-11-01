<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Contracts\RagProviderOperation;
use Rag\Application\Services\ManagedRagReconciliationService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Domain\Entities\RagUsageMetricEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Rag\Domain\ValueObjects\RagAssistantStatus;
use Rag\Domain\ValueObjects\RagOperationStatus;
use Rag\Domain\ValueObjects\RagOperationType;
use Tests\Support\FakeManagedRagProvider;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class ManagedRagReconciliationServiceTest extends TestCase
{
    private string|false $previousEnabled;

    public function testTerminalOperationRepairsOnlyItsOwnUnfinishedDocument(): void
    {
        [$assistant, $document] = $this->scope();
        $operation = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:terminal-repair', $document);
        $operation->complete();
        $document->markUnknownOutcome();
        $provider = $this->provider($assistant);
        $usage = $this->createMock(RagUsageMetricRepositoryInterface::class);
        $usage->expects(self::never())->method('add');
        $service = $this->service($provider, $usage);
        $service->reconcile($operation);
        self::assertSame(RagDocumentStatus::READY, $document->getStatus());
        $document->markUnknownOutcome();
        $operation->fail('PINECONE_OPERATION_SUPERSEDED');
        $service->reconcile($operation);
        self::assertSame(RagDocumentStatus::FAILED, $document->getStatus());
        self::assertSame('PINECONE_OPERATION_SUPERSEDED', $document->getErrorCode());
        $document->markStale();
        $service->reconcile($operation);
        self::assertSame(RagDocumentStatus::STALE, $document->getStatus());
        $document->activateOperation('pc-upsert:new-operation');
        $document->markUnknownOutcome();
        $service->reconcile($operation);
        self::assertSame(RagDocumentStatus::UNKNOWN_OUTCOME, $document->getStatus());
        $provider->assertExhausted();
    }

    protected function setUp(): void
    {
        $this->previousEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        putenv('PINECONE_GLOBAL_ENABLED=true');
    }

    protected function tearDown(): void
    {
        putenv($this->previousEnabled === false ? 'PINECONE_GLOBAL_ENABLED' : 'PINECONE_GLOBAL_ENABLED=' . $this->previousEnabled);
    }

    public function testUnknownOutcomeIsReconciledByOpaqueFileAndType(): void
    {
        [$assistant, $document] = $this->scope();
        $operation = new RagRemoteOperationEntity(
            $assistant,
            RagOperationType::UPSERT_FILE,
            'pc-upsert:0000000000000001',
            $document,
        );
        $operation->markUnknownOutcome();
        $provider = $this->provider($assistant);
        $provider->queueOperation(new RagProviderOperation(
            'op-reconciled',
            'upload_file',
            'completed',
            $document->getProviderFileId(),
            100,
            1.2,
            createdAt: new DateTimeImmutable(),
        ));
        $recorded = null;
        $usage = $this->createMock(RagUsageMetricRepositoryInterface::class);
        $usage->expects(self::once())->method('add')->willReturnCallback(
            static function (RagUsageMetricEntity $metric) use (&$recorded): void {
                $recorded = $metric;
            },
        );

        $this->service($provider, $usage)->reconcile($operation, new DateTimeImmutable('2026-08-23T12:00:00Z'));

        self::assertSame(RagOperationStatus::COMPLETED, $operation->getStatus());
        self::assertSame('op-reconciled', $operation->getProviderOperationId());
        self::assertSame(RagDocumentStatus::READY, $document->getStatus());
        self::assertInstanceOf(RagUsageMetricEntity::class, $recorded);
        self::assertSame(2, $recorded->getQuantity());
        self::assertSame('ingestion_unit', $recorded->getUnit());
        $provider->assertExhausted();
    }

    public function testProcessingOperationIsBoundedlyRescheduled(): void
    {
        [$assistant, $document] = $this->scope();
        $operation = new RagRemoteOperationEntity(
            $assistant,
            RagOperationType::UPSERT_FILE,
            'pc-upsert:0000000000000002',
            $document,
        );
        $operation->markProcessing('op-processing');
        $provider = $this->provider($assistant);
        $provider->queueOperation(new RagProviderOperation(
            'op-processing',
            'upload_file',
            'processing',
            $document->getProviderFileId(),
            50,
        ));

        $this->service($provider)->reconcile($operation, new DateTimeImmutable('2026-08-23T12:00:00Z'));

        self::assertSame(RagOperationStatus::RETRY_WAIT, $operation->getStatus());
        self::assertSame('PINECONE_OPERATION_PENDING', $operation->getErrorCode());
        self::assertSame('2026-08-23T12:00:30+00:00', $operation->getNextAttemptAt()?->format(DATE_ATOM));
        self::assertSame(2, $operation->getAttemptCount());
        $provider->assertExhausted();
    }

    public function testCompletedUploadAlsoMakesAnInitializingAssistantReady(): void
    {
        [$assistant, $document] = $this->scope(false);
        $operation = new RagRemoteOperationEntity(
            $assistant,
            RagOperationType::UPSERT_FILE,
            'pc-upsert:0000000000000003',
            $document,
        );
        $operation->markProcessing('op-completed');
        $provider = $this->provider($assistant);
        $provider->queueOperation(new RagProviderOperation(
            'op-completed',
            'upload_file',
            'completed',
            $document->getProviderFileId(),
        ));

        $this->service($provider)->reconcile($operation, new DateTimeImmutable('2026-08-23T12:00:00Z'));

        self::assertSame(RagOperationStatus::COMPLETED, $operation->getStatus());
        self::assertSame(RagDocumentStatus::READY, $document->getStatus());
        self::assertSame(RagAssistantStatus::READY, $assistant->getStatus());
        $provider->assertExhausted();
    }

    public function testCompletedOperationCannotBeDowngradedByAStaleIndexingRequest(): void
    {
        [$assistant, $document] = $this->scope();
        $operation = new RagRemoteOperationEntity(
            $assistant,
            RagOperationType::UPSERT_FILE,
            'pc-upsert:0000000000000004',
            $document,
        );
        $operation->markProcessing('op-race-safe');
        $operation->complete();

        // Simulates the HTTP request resuming after the worker observed the
        // remote completion. It must not overwrite READY with INDEXING.
        $document->beginIndexing();

        self::assertSame(RagOperationStatus::COMPLETED, $operation->getStatus());
        self::assertSame(RagDocumentStatus::READY, $document->getStatus());
    }

    public function testOldUploadCannotPublishAfterDeleteOrSourceInvalidation(): void
    {
        [$assistant, $document] = $this->scope();
        $upload = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:older-upload-0001', $document);
        $upload->markProcessing('old-upload');
        $delete = new RagRemoteOperationEntity($assistant, RagOperationType::DELETE_FILE, 'pc-delete:new-delete-0001', $document);
        $document->markDeleting();
        $upload->complete();
        self::assertSame(RagDocumentStatus::DELETING, $document->getStatus());
        $delete->complete();
        $upload->complete();
        self::assertSame(RagDocumentStatus::DELETED, $document->getStatus());

        $reindex = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:new-upload-0001', $document);
        $document->markStale();
        $reindex->complete();
        self::assertSame(RagDocumentStatus::STALE, $document->getStatus());
    }

    public function testSupersededFailureDoesNotFailTheNewerUpload(): void
    {
        [$assistant, $document] = $this->scope();
        $old = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:older-upload-0002', $document);
        $old->markProcessing('old-upload');
        new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:newer-upload-0002', $document);
        $document->beginIndexing();
        $provider = $this->provider($assistant);
        $this->service($provider)->reconcile($old);
        self::assertSame('PINECONE_OPERATION_SUPERSEDED', $old->getErrorCode());
        self::assertSame(RagDocumentStatus::INDEXING, $document->getStatus());
        $provider->assertExhausted();
    }

    public function testHistoricalUploadDoesNotResolveANewAmbiguousUpload(): void
    {
        [$assistant, $document] = $this->scope();
        $operation = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:ambiguous-0001', $document);
        $operation->markUnknownOutcome();
        $provider = $this->provider($assistant);
        $provider->queueOperation(new RagProviderOperation('historical', 'upload_file', 'completed', $document->getProviderFileId(), createdAt: new DateTimeImmutable('-1 day')));
        $this->service($provider)->reconcile($operation);
        self::assertSame(RagOperationStatus::RETRY_WAIT, $operation->getStatus());
        self::assertNull($operation->getProviderOperationId());
        self::assertNotSame(RagDocumentStatus::READY, $document->getStatus());
    }

    public function testTerminalOperationIsNotPolledOrChargedTwice(): void
    {
        [$assistant, $document] = $this->scope();
        $operation = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:already-done-01', $document);
        $operation->complete(3);
        $usage = $this->createMock(RagUsageMetricRepositoryInterface::class);
        $usage->expects(self::never())->method('add');
        $provider = $this->provider($assistant);
        $this->service($provider, $usage)->reconcile($operation);
        self::assertSame(RagOperationStatus::COMPLETED, $operation->getStatus());
        $provider->assertExhausted();
    }

    public function testAbandonedPendingOperationBecomesExplicitlyRetryableAfterBoundedReconciliation(): void
    {
        [$assistant, $document] = $this->scope();
        $operation = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:abandoned-pending-1', $document);
        $provider = $this->provider($assistant);
        $service = $this->service($provider);
        for ($i = 0; $i < 11; $i++) {
            $service->reconcile($operation);
        }
        self::assertSame(RagOperationStatus::FAILED, $operation->getStatus());
        self::assertSame(RagDocumentStatus::FAILED, $document->getStatus());
        self::assertSame('PINECONE_RECONCILE_UNRESOLVED', $document->getErrorCode());
        self::assertNull($provider->getLastFile(), 'Reconciliation must never resend source content.');
        $provider->assertExhausted();
    }

    /** @return array{RagAssistantBindingEntity,RagRemoteDocumentEntity} */
    private function scope(bool $assistantReady = true): array
    {
        $actor = new UserEntity(
            new Email('reconcile@example.test'),
            new FirstName('Rag'),
            new LastName('Operator'),
        );
        $workspace = $actor->createWorkspace(new Name('Reconciliation'));
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true, ['context_api' => true]);
        $assistant = new RagAssistantBindingEntity(
            $connection,
            'avw-opaque-reconcile',
            'https://prod-1-data.ke.pinecone.io',
        );
        if ($assistantReady) {
            $assistant->markReady();
        }
        $reflection = new \ReflectionClass(RagRemoteDocumentEntity::class);
        /** @var RagRemoteDocumentEntity $document */
        $document = $reflection->newInstanceWithoutConstructor();
        $properties = [
            'workspace' => $workspace,
            'assistant' => $assistant,
            'providerFileId' => 'avw_opaque_file',
            'updatedAt' => new DateTimeImmutable(),
        ];
        foreach ($properties as $property => $value) {
            $field = $reflection->getProperty($property);
            $field->setValue($document, $value);
        }

        return [$assistant, $document];
    }

    private function provider(RagAssistantBindingEntity $assistant): FakeManagedRagProvider
    {
        $provider = new FakeManagedRagProvider((string) $assistant->getWorkspace()->getId());
        $provider->expectAssistant(new RagAssistantReference(
            'pinecone',
            $assistant->getAssistantName(),
            $assistant->getDataHost(),
            $assistant->getRegion(),
            $assistant->getStatus()->value,
        ));

        return $provider;
    }

    private function service(
        FakeManagedRagProvider $provider,
        ?RagUsageMetricRepositoryInterface $usage = null,
    ): ManagedRagReconciliationService {
        return new ManagedRagReconciliationService(
            $provider,
            $this->createMock(RagWorkspaceConnectionRepositoryInterface::class),
            $this->createMock(RagRemoteOperationRepositoryInterface::class),
            $usage ?? $this->createMock(RagUsageMetricRepositoryInterface::class),
            new OpaqueRagReferenceService(),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(\Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface::class),
        );
    }
}

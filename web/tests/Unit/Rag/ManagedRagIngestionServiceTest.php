<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Dataset\Domain\Entities\FileUnitEntity;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\TestCase;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Contracts\RagProviderOperation;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagClassification;
use Rag\Domain\ValueObjects\RagAssistantStatus;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Rag\Domain\ValueObjects\RagOperationType;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Tests\Support\FakeManagedRagProvider;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;

final class ManagedRagIngestionServiceTest extends TestCase
{
    private string|false $suiteEnabled;

    protected function setUp(): void
    {
        $this->suiteEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        putenv('PINECONE_GLOBAL_ENABLED=true');
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment('PINECONE_GLOBAL_ENABLED', $this->suiteEnabled);
    }

    public function testExplicitSharePointProvenanceUsesOnlyOpaquePineconeMetadata(): void
    {
        $oldEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        $oldReferenceKey = getenv('PINECONE_REFERENCE_KEY');
        putenv('PINECONE_GLOBAL_ENABLED=true');
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
        $path = tempnam(sys_get_temp_dir(), 'avw-rag-test-');
        self::assertIsString($path);
        file_put_contents($path, 'Non-sensitive reference content.');

        try {
            $provenance = $this->provenance();
            $workspace = $provenance->getWorkspace();
            $connection = new RagWorkspaceConnectionEntity($workspace);
            $connection->configure(true, ['context_api' => true]);
            $provider = new FakeManagedRagProvider((string) $workspace->getId());
            $provider->expectAssistant(new RagAssistantReference(
                'pinecone',
                'avw-opaque-assistant',
                'https://prod-1-data.ke.pinecone.io',
                'eu',
                'Ready',
            ));
            $provider->queueOperation(new RagProviderOperation(
                'op-opaque-1',
                'upsert_file',
                'processing',
                'file-opaque',
            ));

            $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
            $connections->method('findForWorkspace')->willReturn($connection);
            $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
            $assistants->method('findForWorkspace')->willReturn(null);
            $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
            $documents->method('findForWorkspaceItem')->willReturn(null);
            $operations = $this->createMock(RagRemoteOperationRepositoryInterface::class);
            $operations->method('findForWorkspaceAndIdempotency')->willReturn(null);
            $em = $this->createMock(EntityManagerInterface::class);
            $em->expects(self::atLeastOnce())->method('flush');

            $service = new ManagedRagIngestionService(
                $provider,
                $connections,
                $assistants,
                $documents,
                $operations,
                new OpaqueRagReferenceService(),
                $em,
            );
            $document = $service->ingest(
                $provenance,
                $path,
                'client-report.txt',
                'Non-sensitive reference content.',
            );

            self::assertNotNull($document);
            $file = $provider->getLastFile();
            self::assertNotNull($file);
            self::assertStringStartsWith('avw_', $file->providerFileId);
            self::assertStringNotContainsString($provenance->getItemId(), json_encode($file->metadata));
            self::assertStringNotContainsString(
                $provenance->getBinding()->getSite()->getConnection()->getTenantId()->value,
                json_encode($file->metadata),
            );
            self::assertTrue($file->metadata['untrusted_external_content']);
            self::assertSame($workspace->getAuthzVersion(), $file->metadata['acl_version']);
            $provider->assertExhausted();
        } finally {
            @unlink($path);
            $this->restoreEnvironment('PINECONE_GLOBAL_ENABLED', $oldEnabled);
            $this->restoreEnvironment('PINECONE_REFERENCE_KEY', $oldReferenceKey);
        }
    }

    public function testDuplicateItemEtagAndHashDoesNotCallProviderAgain(): void
    {
        $provenance = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($provenance);
        $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
        $service = $this->service($provider, $connection, $assistant, $document);

        $result = $service->ingest($provenance, 'unused', 'duplicate.txt', 'unused');

        self::assertSame($document, $result);
        self::assertNull($provider->getLastFile());
        $provider->assertExhausted();
    }

    public function testChangedEtagIsReplacedThenMovedAndRemoved(): void
    {
        $oldEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        $oldReferenceKey = getenv('PINECONE_REFERENCE_KEY');
        putenv('PINECONE_GLOBAL_ENABLED=true');
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
        $path = tempnam(sys_get_temp_dir(), 'avw-rag-lifecycle-');
        self::assertIsString($path);
        file_put_contents($path, 'Non-sensitive reference content.');
        try {
            $provenance = $this->provenance();
            [$connection, $assistant, $document] = $this->existingDocument($provenance, false);
            $reflection = new \ReflectionClass($document);
            $etag = $reflection->getProperty('etag');
            $etag->setValue($document, 'etag-previous');
            $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
            $provider->expectAssistant(new RagAssistantReference(
                'pinecone',
                $assistant->getAssistantName(),
                $assistant->getDataHost(),
                $assistant->getRegion(),
                $assistant->getStatus()->value,
            ));
            $provider->queueOperation(new RagProviderOperation(
                'op-replace',
                'upload_file',
                'completed',
                $document->getProviderFileId(),
            ));
            $provider->queueOperation(new RagProviderOperation(
                'op-delete',
                'delete_file',
                'completed',
                $document->getProviderFileId(),
            ));
            $service = $this->service($provider, $connection, $assistant, $document);

            $service->ingest($provenance, $path, 'report.txt', 'Non-sensitive reference content.');
            self::assertSame('etag-1', $document->getEtag());
            self::assertSame(RagDocumentStatus::READY, $document->getStatus());
            self::assertSame(RagAssistantStatus::READY, $assistant->getStatus());
            self::assertNotNull($provider->getLastFile());

            $service->markStale($provenance);
            self::assertSame(RagDocumentStatus::STALE, $document->getStatus());

            $service->remove($provenance);
            self::assertSame(RagDocumentStatus::DELETED, $document->getStatus());
            $provider->assertExhausted();
        } finally {
            @unlink($path);
            $this->restoreEnvironment('PINECONE_GLOBAL_ENABLED', $oldEnabled);
            $this->restoreEnvironment('PINECONE_REFERENCE_KEY', $oldReferenceKey);
        }
    }

    public function testExplicitRetryOfFailedIndexingReusesTheLocalSource(): void
    {
        $oldReferenceKey = getenv('PINECONE_REFERENCE_KEY');
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
        $path = tempnam(sys_get_temp_dir(), 'avw-rag-retry-');
        self::assertIsString($path);
        file_put_contents($path, 'Non-sensitive reference content.');

        try {
            $provenance = $this->provenance();
            [$connection, $assistant, $document] = $this->existingDocument($provenance);
            $document->fail('PINECONE_REQUEST_INVALID');
            $key = 'pc-upsert:' . hash('sha256', implode(':', [
                (string) $provenance->getWorkspace()->getId(),
                $document->getProviderFileId(),
                $provenance->getContentHash(),
                (string) $provenance->getSourceVersion(),
                (string) $provenance->getWorkspace()->getAuthzVersion(),
            ]));
            $operation = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, $key, $document);
            $operation->fail('PINECONE_REQUEST_INVALID');
            $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
            $provider->expectAssistant(new RagAssistantReference(
                'pinecone',
                $assistant->getAssistantName(),
                $assistant->getDataHost(),
                $assistant->getRegion(),
                $assistant->getStatus()->value,
            ));
            $provider->queueOperation(new RagProviderOperation(
                'op-retry',
                'upsert_file',
                'completed',
                $document->getProviderFileId(),
            ));
            $service = $this->service($provider, $connection, $assistant, $document, $operation);

            $result = $service->ingest($provenance, $path, 'report.txt', 'Non-sensitive reference content.');

            self::assertSame($document, $result);
            self::assertSame(RagDocumentStatus::READY, $document->getStatus());
            self::assertSame(1, $operation->getAttemptCount());
            self::assertNull($operation->getErrorCode());
            self::assertNotNull($provider->getLastFile());
            $provider->assertExhausted();
        } finally {
            @unlink($path);
            $this->restoreEnvironment('PINECONE_REFERENCE_KEY', $oldReferenceKey);
        }
    }

    public function testExplicitReindexRefreshesOpaqueMetadataWithoutChangingTheRemoteFileId(): void
    {
        $oldReferenceKey = getenv('PINECONE_REFERENCE_KEY');
        putenv('PINECONE_REFERENCE_KEY=rotated-test-reference-key-with-32-characters');
        $path = tempnam(sys_get_temp_dir(), 'avw-rag-rotate-');
        self::assertIsString($path);
        file_put_contents($path, 'Non-sensitive reference content.');

        try {
            $provenance = $this->provenance();
            [$connection, $assistant, $document] = $this->existingDocument($provenance);
            $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
            $provider->expectAssistant(new RagAssistantReference(
                'pinecone',
                $assistant->getAssistantName(),
                $assistant->getDataHost(),
                $assistant->getRegion(),
                $assistant->getStatus()->value,
            ));
            $provider->queueOperation(new RagProviderOperation(
                'op-reference-rotation',
                'upsert_file',
                'completed',
                $document->getProviderFileId(),
            ));
            $service = $this->service($provider, $connection, $assistant, $document);

            $result = $service->ingest(
                $provenance,
                $path,
                'report.txt',
                'Non-sensitive reference content.',
                force: true,
            );

            self::assertSame($document, $result);
            self::assertSame(RagDocumentStatus::READY, $document->getStatus());
            $file = $provider->getLastFile();
            self::assertNotNull($file);
            self::assertSame($document->getProviderFileId(), $file->providerFileId);
            self::assertSame(
                (new OpaqueRagReferenceService())->reference(
                    'workspace',
                    (string) $provenance->getWorkspace()->getId(),
                ),
                $file->metadata['workspace_ref'],
            );
            $provider->assertExhausted();
        } finally {
            @unlink($path);
            $this->restoreEnvironment('PINECONE_REFERENCE_KEY', $oldReferenceKey);
        }
    }

    public function testDeletedIdenticalSourceCanBeIngestedAgain(): void
    {
        $previous = getenv('PINECONE_REFERENCE_KEY');
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
        $path = tempnam(sys_get_temp_dir(), 'rag-recreate-');
        file_put_contents($path, 'Content');
        try {
            $provenance = $this->provenance();
            [$connection, $assistant, $document] = $this->existingDocument($provenance);
            $document->markDeleted();
            $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
            $provider->expectAssistant(new RagAssistantReference('pinecone', $assistant->getAssistantName(), $assistant->getDataHost(), 'eu', 'ready'));
            $provider->queueOperation(new RagProviderOperation('recreated', 'upload_file', 'completed', $document->getProviderFileId()));
            $this->service($provider, $connection, $assistant, $document)->ingest($provenance, $path, 'report.txt', 'Content');
            self::assertSame(RagDocumentStatus::READY, $document->getStatus());
            self::assertNotNull($provider->getLastFile());
            $provider->assertExhausted();
        } finally {
            @unlink($path);
            $this->restoreEnvironment('PINECONE_REFERENCE_KEY', $previous);
        }
    }

    public function testClassificationChangeReindexesMetadataEvenWhenContentIsUnchanged(): void
    {
        $previous = getenv('PINECONE_REFERENCE_KEY');
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
        $path = tempnam(sys_get_temp_dir(), 'rag-reclassify-');
        file_put_contents($path, 'Content');
        try {
            $provenance = $this->provenance();
            [$connection, $assistant, $document] = $this->existingDocument($provenance);
            $document->markReady();
            $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
            $provider->expectAssistant(new RagAssistantReference('pinecone', $assistant->getAssistantName(), $assistant->getDataHost(), 'eu', 'ready'));
            $provider->queueOperation(new RagProviderOperation('reclassified', 'upload_file', 'completed', $document->getProviderFileId()));
            $this->service($provider, $connection, $assistant, $document)->ingest($provenance, $path, 'report.txt', 'Content', RagClassification::PUBLIC);
            self::assertSame(RagClassification::PUBLIC, $document->getClassification());
            self::assertSame('public', $provider->getLastFile()?->metadata['classification']);
            $provider->assertExhausted();
        } finally {
            @unlink($path);
            $this->restoreEnvironment('PINECONE_REFERENCE_KEY', $previous);
        }
    }

    public function testFailedDeletionCanBeExplicitlyRetried(): void
    {
        $provenance = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($provenance);
        $operation = new RagRemoteOperationEntity($assistant, RagOperationType::DELETE_FILE, 'pc-delete:retryable-delete-1', $document);
        $operation->fail('PINECONE_UNAVAILABLE');
        $document->fail('PINECONE_UNAVAILABLE');
        $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
        $provider->expectAssistant(new RagAssistantReference('pinecone', $assistant->getAssistantName(), $assistant->getDataHost(), 'eu', 'ready'));
        $provider->queueOperation(new RagProviderOperation('delete-retry', 'delete_file', 'completed', $document->getProviderFileId()));
        $this->service($provider, $connection, $assistant, $document, $operation)->remove($provenance);
        self::assertSame(RagDocumentStatus::DELETED, $document->getStatus());
        self::assertSame(\Rag\Domain\ValueObjects\RagOperationStatus::COMPLETED, $operation->getStatus());
        $provider->assertExhausted();
    }

    /** A failed delete used to be abandoned, leaving the file at the provider. */
    public function testAFailedDeletionKeepsItsIntentForTheReconciliationWorker(): void
    {
        $provenance = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($provenance);
        $document->markReady();
        $provider = $this->createMock(\Rag\Application\Contracts\ManagedRagProviderInterface::class);
        $provider->method('deleteFile')->willThrowException(new \Rag\Infrastructure\Pinecone\PineconeClientException('PINECONE_UNAVAILABLE'));
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('findForWorkspaceItem')->willReturn($document);
        $queued = null;
        $operations = $this->createMock(RagRemoteOperationRepositoryInterface::class);
        $operations->method('add')->willReturnCallback(static function ($operation) use (&$queued) { $queued = $operation; });
        $service = new ManagedRagIngestionService($provider, $connections, $this->createMock(RagAssistantBindingRepositoryInterface::class), $documents, $operations, new OpaqueRagReferenceService(true), $this->createMock(EntityManagerInterface::class));
        putenv('PINECONE_GLOBAL_ENABLED=true');

        $service->remove($provenance);

        self::assertSame(RagDocumentStatus::DELETING, $document->getStatus(), 'still excluded from search');
        self::assertSame(\Rag\Domain\ValueObjects\RagOperationStatus::RETRY_WAIT, $queued->getStatus());
        self::assertSame('PINECONE_UNAVAILABLE', $queued->getErrorCode());
    }

    public function testGlobalCutoffPersistsDeletionAndOnlyReplaysItAfterReenablement(): void
    {
        $provenance = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($provenance);
        $document->markReady();
        $provider = new FakeManagedRagProvider((string) $provenance->getWorkspace()->getId());
        $provider->expectAssistant(new RagAssistantReference('pinecone', $assistant->getAssistantName(), $assistant->getDataHost(), 'eu', 'ready'));
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);
        $connections->method('listEnabledAfter')->willReturn([$connection]);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('findForWorkspaceItem')->willReturn($document);
        $queued = null;
        $operations = $this->createMock(RagRemoteOperationRepositoryInterface::class);
        $operations->method('add')->willReturnCallback(static function ($operation) use (&$queued) { $queued = $operation; });
        $operations->method('findDueForWorkspace')->willReturnCallback(static function () use (&$queued) { return [$queued]; });
        $em = $this->createMock(EntityManagerInterface::class);
        $service = new ManagedRagIngestionService($provider, $connections, $this->createMock(RagAssistantBindingRepositoryInterface::class), $documents, $operations, new OpaqueRagReferenceService(true), $em);
        putenv('PINECONE_GLOBAL_ENABLED=false');
        $service->remove($provenance);
        self::assertNotNull($queued);
        self::assertSame(RagDocumentStatus::DELETING, $document->getStatus());
        self::assertSame('PINECONE_DELETE_DEFERRED', $queued->getErrorCode());
        self::assertNull($queued->getProviderOperationId());
        $provider->assertExhausted();
        $reconciliation = new \Rag\Application\Services\ManagedRagReconciliationService($provider, $connections, $operations, $this->createMock(\Rag\Domain\Repositories\RagUsageMetricRepositoryInterface::class), new OpaqueRagReferenceService(true), $em, $this->createMock(\Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface::class));
        self::assertSame(0, $reconciliation->reconcileAll());
        $reconciliation->reconcile($queued);
        self::assertSame('PINECONE_DELETE_DEFERRED', $queued->getErrorCode());
        $provider->assertExhausted();
        putenv('PINECONE_GLOBAL_ENABLED=true');
        $provider->queueOperation(new RagProviderOperation('deferred-delete', 'delete_file', 'completed', $document->getProviderFileId()));
        self::assertSame(1, $reconciliation->reconcileAll());
        self::assertSame(RagDocumentStatus::DELETED, $document->getStatus());
        self::assertSame(\Rag\Domain\ValueObjects\RagOperationStatus::COMPLETED, $queued->getStatus());
        self::assertNull($provider->getLastFile(), 'Deferred cleanup cannot ingest content.');
        $provider->assertExhausted();
    }

    public function testCancellationDuringProviderUploadInvalidatesItsAuthorityWithoutDeletingSharedFile(): void
    {
        $provenance = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($provenance);
        $provider = $this->createMock(\Rag\Application\Contracts\ManagedRagProviderInterface::class);
        $provider->expects(self::never())->method('deleteFile');
        $provider->expects(self::never())->method('deleteAssistant');
        $service = $this->service($provider, $connection, $assistant, $document);
        $provider->expects(self::once())->method('upsertFile')->willReturnCallback(static function () use ($service, $provenance, $document) {
            $service->invalidateProvenance($provenance);
            return new RagProviderOperation('cancelled-upload', 'upload_file', 'completed', $document->getProviderFileId());
        });
        $path = tempnam(sys_get_temp_dir(), 'rag-cancel-');
        file_put_contents($path, 'Synthetic cancellation fixture.');
        try {
            $service->ingest($provenance, $path, 'fixture.txt', 'Synthetic cancellation fixture.', force: true);
            self::assertSame(RagDocumentStatus::STALE, $document->getStatus());
            self::assertSame(\Microsoft\Domain\ValueObjects\SharePointProvenanceState::DELETED_LOCAL, $provenance->getState());
        } finally { @unlink($path); }
    }

    public function testProviderCompletionCannotPublishAnAuthorityRevokedBeforeItsDocumentWasInvalidated(): void
    {
        $provenance = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($provenance);
        $provider = $this->createMock(\Rag\Application\Contracts\ManagedRagProviderInterface::class);
        $provider->expects(self::once())->method('upsertFile')->willReturnCallback(static function () use ($provenance, $document) {
            $provenance->markLocalDeleted();
            return new RagProviderOperation('revoked-upload', 'upload_file', 'completed', $document->getProviderFileId());
        });
        $path = tempnam(sys_get_temp_dir(), 'rag-revoked-');
        file_put_contents($path, 'Synthetic authority fixture.');
        try {
            $this->service($provider, $connection, $assistant, $document)->ingest($provenance, $path, 'fixture.txt', 'Synthetic authority fixture.', force: true);
            self::assertSame(RagDocumentStatus::STALE, $document->getStatus());
        } finally { @unlink($path); }
    }

    public function testCompensationForOldProvenanceCannotInvalidateNewDocumentOperation(): void
    {
        $old = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($old);
        $new = clone $old;
        (new \ReflectionProperty($new, 'id'))->setValue($new, new Id());
        (new \ReflectionProperty($new, 'sourceVersion'))->setValue($new, 2);
        $document->replaceSource($new, RagClassification::INTERNAL);
        $newOperation = new RagRemoteOperationEntity($assistant, RagOperationType::UPSERT_FILE, 'pc-upsert:new-attempt-operation', $document);
        $provider = $this->createMock(\Rag\Application\Contracts\ManagedRagProviderInterface::class);
        $provider->expects(self::never())->method('deleteFile');
        $provider->expects(self::never())->method('upsertFile');
        // Simulate a repository selection racing with replacement of the row.
        $this->service($provider, $connection, $assistant, $document)->invalidateProvenance($old);
        self::assertSame(\Microsoft\Domain\ValueObjects\SharePointProvenanceState::DELETED_LOCAL, $old->getState());
        self::assertSame(\Microsoft\Domain\ValueObjects\SharePointProvenanceState::CURRENT, $new->getState());
        self::assertTrue($newOperation->controlsDocument());
        $newOperation->complete();
        self::assertSame(RagDocumentStatus::READY, $document->getStatus());
        self::assertSame($new, $document->getProvenance());
    }

    public function testCancelledProvenanceCannotStartAnotherProviderRequest(): void
    {
        $provenance = $this->provenance();
        [$connection, $assistant, $document] = $this->existingDocument($provenance);
        $provenance->markLocalDeleted();
        $provider = $this->createMock(\Rag\Application\Contracts\ManagedRagProviderInterface::class);
        $provider->expects(self::never())->method('upsertFile');
        $provider->expects(self::never())->method('ensureAssistant');
        $this->expectExceptionMessage('PINECONE_SOURCE_INVALIDATED');
        $this->service($provider, $connection, $assistant, $document)->ingest($provenance, 'unused', 'unused.txt', 'unused', force: true);
    }

    private function provenance(): SharePointDocumentProvenanceEntity
    {
        $actor = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User'),
        );
        $workspace = $actor->createWorkspace(new Name('Enterprise'));
        $tenant = new MicrosoftTenantConnectionEntity(
            $workspace,
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
        );
        $tenant->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity(
            $workspace,
            $tenant,
            'tenant.sharepoint.com,site,web',
            'https://tenant.sharepoint.com/sites/team',
            $urls,
        );
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-sensitive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
        );
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client', $actor);
        $binding = new SharePointBindingEntity($folder, $site, $drive, 'root-id', '/');
        $file = new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey('sources/sharepoint/test.txt'),
            new Url(),
            new Size(32),
        );
        $unit = new FileUnitEntity($file, new Id());
        $unit->setOwner($workspace, $actor);

        return new SharePointDocumentProvenanceEntity(
            $binding,
            $unit,
            $actor,
            'sharepoint-sensitive-item-id',
            'https://tenant.sharepoint.com/sites/team/Documents/report.txt',
            'etag-1',
            'ctag-1',
            hash('sha256', 'Non-sensitive reference content.'),
            32,
            'text/plain',
            null,
            '22222222-2222-4222-8222-222222222222',
            1,
        );
    }

    /** @return array{RagWorkspaceConnectionEntity,RagAssistantBindingEntity,RagRemoteDocumentEntity} */
    private function existingDocument(
        SharePointDocumentProvenanceEntity $provenance,
        bool $assistantReady = true,
    ): array {
        $connection = new RagWorkspaceConnectionEntity($provenance->getWorkspace());
        $connection->configure(true, ['context_api' => true]);
        $assistant = new RagAssistantBindingEntity(
            $connection,
            'avw-existing-assistant',
            'https://prod-1-data.ke.pinecone.io',
        );
        if ($assistantReady) {
            $assistant->markReady();
        }
        $document = new RagRemoteDocumentEntity(
            $assistant,
            $provenance,
            'avw_existing_file',
            $provenance->getBinding()->getSite()->getConnection()->getTenantId()->value,
            $provenance->getBinding()->getSite()->getSiteId(),
            $provenance->getBinding()->getDrive()->getDriveId(),
            RagClassification::INTERNAL,
        );

        return [$connection, $assistant, $document];
    }

    private function service(
        \Rag\Application\Contracts\ManagedRagProviderInterface $provider,
        RagWorkspaceConnectionEntity $connection,
        RagAssistantBindingEntity $assistant,
        RagRemoteDocumentEntity $document,
        ?RagRemoteOperationEntity $existingOperation = null,
    ): ManagedRagIngestionService {
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('findForWorkspace')->willReturn($assistant);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('findForWorkspaceItem')->willReturn($document);
        $documents->method('findForProvenance')->willReturn($document);
        $operations = $this->createMock(RagRemoteOperationRepositoryInterface::class);
        $operations->method('findForWorkspaceAndIdempotency')->willReturn($existingOperation);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::any())->method('flush');
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work) => $work());

        return new ManagedRagIngestionService(
            $provider,
            $connections,
            $assistants,
            $documents,
            $operations,
            new OpaqueRagReferenceService(configuredReferenceKey: getenv('PINECONE_REFERENCE_KEY') ?: 'unit-test-only-reference-key-with-32-characters'),
            $em,
        );
    }

    private function restoreEnvironment(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }
}

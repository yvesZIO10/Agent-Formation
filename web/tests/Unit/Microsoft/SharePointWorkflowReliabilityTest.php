<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Cron\Application\Services\SchedulerHealthProbe;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Import\SharePointContentReaderInterface;
use Microsoft\Application\Import\SharePointImportPolicy;
use Microsoft\Application\Import\SharePointImportQuota;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Application\Import\SharePointRagIngestionService;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointPage;
use Microsoft\Application\SharePoint\SharePointSourceStatusService;
use Microsoft\Application\SharePoint\SharePointSourceSynchronizationService;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointProvenanceState;
use Microsoft\Domain\ValueObjects\SharePointSourceState;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use PHPUnit\Framework\TestCase;
use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\RagPlatformReadinessService;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use ReflectionClass;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;

final class SharePointWorkflowReliabilityTest extends TestCase
{
    private array $environment = [];

    public function testSlowFirstPageStillAdvancesItsCheckpoint(): void
    {
        [$source, $browser, $sync] = $this->fixture();
        $browser->expects(self::once())->method('children')->willReturnCallback(function (): SharePointPage {
            usleep(15_100_000);
            return new SharePointPage([$this->item('first', true), $this->item('second', true)], null, 'slow');
        });
        $sync->synchronize($source);
        $cursor = json_decode($source->getSyncCursor(), true);
        self::assertSame(1, $cursor['progress']['discovered']);
        self::assertSame(1, $cursor['pending'][0]['offset']);
        self::assertFalse($cursor['discovery_complete']);
    }

    public function testConcurrentSourceSynchronizationDoesNotReadOrOverwriteCursor(): void
    {
        [$source, $browser, $sync, , , , , , $em] = $this->fixture();
        $db = $this->createMock(\Doctrine\DBAL\Connection::class);
        $db->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\MySQLPlatform());
        $db->expects(self::once())->method('fetchOne')->with('SELECT GET_LOCK(?, 0)', ['sharepoint-sync-' . $source->getId()])->willReturn(0);
        $em->method('getConnection')->willReturn($db);
        $em->expects(self::never())->method('refresh');
        $browser->expects(self::never())->method('children');
        $before = $source->getSyncCursor();
        $sync->synchronize($source);
        self::assertSame($before, $source->getSyncCursor());
    }

    public function testSourceLockIsReleasedWhenRefreshingTheCursorFails(): void
    {
        [$source, $browser, $sync, , , , , , $em] = $this->fixture();
        $db = $this->createMock(\Doctrine\DBAL\Connection::class);
        $db->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\MySQLPlatform());
        $db->expects(self::exactly(2))->method('fetchOne')->withConsecutive(
            ['SELECT GET_LOCK(?, 0)', ['sharepoint-sync-' . $source->getId()]],
            ['SELECT RELEASE_LOCK(?)', ['sharepoint-sync-' . $source->getId()]],
        )->willReturn(1);
        $em->method('getConnection')->willReturn($db);
        $em->expects(self::once())->method('refresh')->with($source)->willThrowException(new \RuntimeException('refresh failed'));
        $browser->expects(self::never())->method('children');
        $this->expectException(\RuntimeException::class);
        $sync->synchronize($source);
    }

    protected function setUp(): void
    {
        foreach ([
            'PINECONE_GLOBAL_ENABLED' => 'true',
            'PINECONE_API_VERSION' => '2026-04',
            'PINECONE_REFERENCE_KEY' => 'test-only-reference-key-with-32-characters',
            'PINECONE_REGION' => 'eu',
            'SHAREPOINT_SYNC_BATCH_ITEMS' => '20',
            'MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_WORKSPACE' => '2000',
            'MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_TENANT' => '10000',
        ] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testExactBatchBoundaryRetainsNextPageAndNeverReconcilesIncompleteDiscovery(): void
    {
        [$source, $browser, $sync, , $provenance] = $this->fixture();
        $first = array_map(fn(int $i) => $this->item('file-' . $i), range(1, 20));
        $browser->expects(self::exactly(2))->method('children')->willReturnCallback(
            function ($context, $drive, $parent, $continuation, $limit) use ($first): SharePointPage {
                self::assertSame(100, $limit);
                return $continuation === null
                    ? new SharePointPage($first, 'next-page', 'test')
                    : new SharePointPage([$this->item('last-file')], null, 'test');
            },
        );
        $provenance->expects(self::once())->method('listForBinding')->willReturn([]);

        $sync->synchronize($source);
        $cursor = json_decode($source->getSyncCursor(), true);
        self::assertFalse($cursor['discovery_complete']);
        self::assertSame('next-page', $cursor['pending'][0]['continuation']);
        self::assertSame(20, $cursor['progress']['discovered']);

        $sync->synchronize($source);
        $cursor = json_decode($source->getSyncCursor(), true);
        self::assertTrue($cursor['discovery_complete']);
        self::assertCount(21, $cursor['seen']);
    }

    public function testOversizedPageResumesAtOffsetWithoutDuplicateJobsOrLostContinuation(): void
    {
        [$source, $browser, $sync, , , $jobs] = $this->fixture();
        $page = new SharePointPage(array_map(fn(int $i) => $this->item('file-' . $i), range(1, 25)), null, 'test');
        $browser->expects(self::exactly(2))->method('children')->willReturn($page);
        $jobs->expects(self::exactly(25))->method('add');

        $sync->synchronize($source);
        $cursor = json_decode($source->getSyncCursor(), true);
        self::assertFalse($cursor['discovery_complete']);
        self::assertSame(20, $cursor['pending'][0]['offset']);

        $sync->synchronize($source);
        $cursor = json_decode($source->getSyncCursor(), true);
        self::assertTrue($cursor['discovery_complete']);
        self::assertSame(25, $cursor['progress']['discovered']);
        self::assertCount(25, $cursor['seen']);
    }

    public function testFullQueuePreservesCurrentItemWithoutDuplicatingEarlierFolders(): void
    {
        [$source, $browser, $sync, , , $jobs] = $this->fixture();
        $jobs->method('countActiveForWorkspace')->willReturn(2000);
        $browser->expects(self::exactly(2))->method('children')->willReturn(new SharePointPage([
            $this->item('subfolder', true), $this->item('file'),
        ], null, 'test'));

        $sync->synchronize($source);
        $sync->synchronize($source);
        $cursor = json_decode($source->getSyncCursor(), true);
        self::assertFalse($cursor['discovery_complete']);
        self::assertCount(2, $cursor['pending']);
        self::assertSame(1, $cursor['pending'][0]['offset']);
        self::assertSame(1, $cursor['progress']['discovered']);
        self::assertSame(2, $cursor['progress']['deferred']);
    }

    public function testInterruptionCheckpointsCompletedPageAndRetriesOnlyFailedPage(): void
    {
        [$source, $browser, $sync] = $this->fixture();
        $requests = [];
        $browser->expects(self::exactly(3))->method('children')->willReturnCallback(
            function ($context, $drive, $parent, $continuation) use (&$requests): SharePointPage {
                $requests[] = $continuation;
                if (count($requests) === 2) {
                    throw new GraphClientException('GRAPH_THROTTLED', 'Retry later.', 429);
                }
                return $continuation === null
                    ? new SharePointPage([$this->item('first')], 'next-page', 'test')
                    : new SharePointPage([$this->item('last')], null, 'test');
            },
        );

        $sync->synchronize($source);
        self::assertSame(SharePointSourceState::INTERRUPTED, $source->getState());
        $cursor = json_decode($source->getSyncCursor(), true);
        self::assertSame('next-page', $cursor['pending'][0]['continuation']);
        self::assertSame(1, $cursor['progress']['discovered']);

        $sync->synchronize($source);
        self::assertSame([null, 'next-page', 'next-page'], $requests);
        self::assertSame(2, json_decode($source->getSyncCursor(), true)['progress']['discovered']);
    }

    public function testSuspendedSourceAndRevokedBindingNeverReachGraph(): void
    {
        [$source, $browser, $sync, , , , $status] = $this->fixture();
        $browser->expects(self::never())->method('children');
        $source->suspend();
        $sync->synchronize($source);
        self::assertSame(SharePointSourceState::SUSPENDED, $source->getState());
        $source->resume();
        $source->getBinding()->revoke();
        $sync->synchronize($source);
        self::assertSame('SHAREPOINT_SOURCE_ACCESS_REQUIRED', $source->getErrorCode());
        self::assertSame('action_required', $status->snapshot($source)['state']);
    }

    /** @dataProvider nonDeletionErrors */
    public function testFreshnessFailureNeverDeletesSharedDocument(\Throwable $error): void
    {
        [$source, $browser, , $imports] = $this->fixture();
        $record = $this->record($source);
        $browser->method('itemWithinRoot')->willThrowException($error);
        try {
            $imports->freshness($record, $this->context($source));
            self::fail('A non-deletion error must propagate to the caller.');
        } catch (\Throwable $actual) {
            self::assertSame($error, $actual);
        }
        self::assertSame(SharePointProvenanceState::CURRENT, $record->getState());
    }

    public static function nonDeletionErrors(): iterable
    {
        yield 'throttled' => [new GraphClientException('GRAPH_THROTTLED', 'Retry.', 429)];
        yield 'unavailable' => [new GraphClientException('GRAPH_UNAVAILABLE', 'Retry.', 503)];
        yield 'timeout' => [new GraphClientException('GRAPH_TIMEOUT', 'Retry.')];
        yield 'user permission denied' => [new GraphClientException('GRAPH_ACCESS_DENIED', 'Denied.', 403)];
        yield 'invalid payload' => [new DomainException('Invalid response.')];
    }

    public function testConfirmedMissingSourceInvalidatesItsProvenance(): void
    {
        [$source, $browser, , $imports] = $this->fixture();
        $record = $this->record($source);
        $browser->method('itemWithinRoot')->willThrowException(new GraphClientException('GRAPH_NOT_FOUND', 'Gone.', 404));
        $imports->freshness($record, $this->context($source));
        self::assertSame(SharePointProvenanceState::SOURCE_MISSING, $record->getState());
    }


    public function testRetryableDownloadKeepsSafeCodeAndRetryAfter(): void
    {
        [$source, , , $imports, , , , $content] = $this->fixture();
        $job = $this->job($source);
        $content->method('download')->willThrowException(
            new \Microsoft\Application\Import\SharePointImportRetryableException('GRAPH_THROTTLED', 120),
        );
        try {
            $imports->process($job, $this->context($source));
            self::fail('The dependency error must be surfaced.');
        } catch (\Microsoft\Application\Import\SharePointImportRetryableException) {
            self::assertSame(\Microsoft\Domain\ValueObjects\SharePointImportState::RETRY_WAIT, $job->getState());
            self::assertSame('GRAPH_THROTTLED', $job->getErrorCode());
            self::assertGreaterThanOrEqual(time() + 119, $job->getNextAttemptAt()->getTimestamp());
        }
    }

    public function testRevokedQueuedImportNeverDownloads(): void
    {
        [$source, , , $imports, , , , $content] = $this->fixture();
        $job = $this->job($source);
        $source->getBinding()->revoke();
        $content->expects(self::never())->method('download');
        try {
            $imports->process($job, $this->context($source));
            self::fail('Revoked binding must stop processing.');
        } catch (GraphClientException $error) {
            self::assertSame('SHAREPOINT_SOURCE_ACCESS_REQUIRED', $error->publicCode);
            self::assertSame(\Microsoft\Domain\ValueObjects\SharePointImportState::FAILED, $job->getState());
        }
    }

    public function testSecondWorkerCannotDownloadAnAlreadyClaimedJob(): void
    {
        [$source, , , $imports, , , , $content, $em] = $this->fixture();
        $job = $this->job($source);
        $job->beginDownload();
        $em->expects(self::exactly(2))->method('refresh')->withConsecutive(
            [$source->getBinding()->getDrive(), \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE],
            [$job, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE],
        );
        $content->expects(self::never())->method('download');
        $this->expectException(DomainException::class);
        $imports->process($job, $this->context($source));
    }

    public function testCancellationDuringDownloadCleansQuarantineAndNeverIndexes(): void
    {
        [$source, , , $imports, , , , $content, $em] = $this->fixture();
        $job = $this->job($source);
        $path = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-test-');
        file_put_contents($path, 'Test document.');
        $content->method('download')->willReturnCallback(static function () use ($job, $path) {
            $job->cancel();
            return new \Microsoft\Application\Import\SharePointContentDownload($path, 14, hash_file('sha256', $path), 'text/plain');
        });
        try {
            $imports->process($job, $this->context($source));
            self::fail('Cancellation must stop ingestion.');
        } catch (DomainException) {
            self::assertSame(\Microsoft\Domain\ValueObjects\SharePointImportState::CANCELLED, $job->getState());
            self::assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) { unlink($path); }
        }
    }

    public function testSpecificPolicyFailureIsNotReclassifiedAsRecoverableServiceFailure(): void
    {
        [$source, , , $imports, , , , $content] = $this->fixture();
        $job = $this->job($source);
        $content->method('download')->willReturnCallback(function () use ($job): never {
            $job->fail('IMPORT_POLICY_FAILED');
            throw new DomainException('Rejected content.');
        });
        try {
            $imports->process($job, $this->context($source));
            self::fail('Rejected content must fail.');
        } catch (DomainException) {
            self::assertSame('IMPORT_POLICY_FAILED', $job->getErrorCode());
        }
    }

    public function testEquivalentVersionInAnotherBindingDoesNotPreventImportIntoThisSource(): void
    {
        [$source, , , $imports, $provenance] = $this->fixture();
        $binding = $source->getBinding();
        $other = new SharePointBindingEntity(
            new WorkFolderEntity($source->getWorkspace(), WorkFolderType::CLIENT, 'Other source'),
            $binding->getSite(), $binding->getDrive(), 'root', '/',
        );
        $provenance->method('findEquivalent')->willReturn($this->record($source));
        $job = $imports->request($source->getWorkspace()->getOwner(), $other, $this->context($source),
            'file', 'etag', 'different-binding:0123456789abcdef');
        self::assertSame($other, $job->getBinding());
    }


    public function testIdempotentRequestWithoutExplicitEtagReturnsExistingReservation(): void
    {
        [$source, , , $imports, , $jobs] = $this->fixture();
        $job = $this->job($source);
        $jobs->method('findForWorkspaceAndIdempotency')->willReturn($job);
        self::assertSame($job, $imports->request($source->getWorkspace()->getOwner(), $source->getBinding(),
            $this->context($source), 'file', null, $job->getIdempotencyKey()));
    }

    /** @dataProvider rejectedContent */
    public function testContentFailureKeepsPreciseReasonAndNeverPublishes(string $mime, string $code): void
    {
        [$source, , , , $provenance, , , , $em] = $this->fixture();
        $job = $this->job($source); $job->beginDownload();
        $reader = $this->createMock(\Ai\Infrastructure\Services\DocumentReader\DocumentReader::class);
        $reader->expects($mime === 'text/html' ? self::never() : self::once())->method('read')->willReturn('');
        $provenance->expects(self::never())->method('add');
        $ingestion = new SharePointRagIngestionService(
            $this->createMock(\Microsoft\Application\Import\SharePointMalwareScannerInterface::class),
            new SharePointImportPolicy(), $reader, $provenance,
            (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor(), $em,
        );
        $path = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-content-test-');
        file_put_contents($path, 'Test document.');
        try {
            $ingestion->ingest($job, new \Microsoft\Application\Import\SharePointContentDownload(
                $path, 14, hash_file('sha256', $path), $mime,
            ), $source->getConnection()->getServiceClientId()->value);
            self::fail('Invalid content must not publish.');
        } catch (\Microsoft\Application\Import\SharePointImportContentException $error) {
            self::assertSame($code, $error->publicCode);
            self::assertSame($code, $job->getErrorCode());
            self::assertSame('failed', $job->getState()->value);
            self::assertFileDoesNotExist($path);
        } finally { if (is_file($path)) { unlink($path); } }
    }
    public static function rejectedContent(): iterable
    {
        yield 'mislabelled HTML' => ['text/html', 'IMPORT_MIME_MISMATCH'];
        yield 'no usable text' => ['text/plain', 'IMPORT_NO_EXTRACTABLE_TEXT'];
    }
    public function testCancellationDuringScanningStopsExtractionAndRemovesQuarantine(): void
    {
        [$source, , , , $provenance, , , , $em] = $this->fixture();
        $job = $this->job($source);
        $job->beginDownload();
        $scanner = $this->createMock(\Microsoft\Application\Import\SharePointMalwareScannerInterface::class);
        $scanner->method('assertClean')->willReturnCallback(static fn() => $job->cancel());
        $reader = $this->createMock(\Ai\Infrastructure\Services\DocumentReader\DocumentReader::class);
        $reader->expects(self::never())->method('read');
        $provenance->expects(self::never())->method('add');
        $ingestion = new SharePointRagIngestionService($scanner, new SharePointImportPolicy(), $reader, $provenance,
            (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor(), $em);
        $path = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-test-');
        file_put_contents($path, 'Test document.');
        $download = new \Microsoft\Application\Import\SharePointContentDownload($path, 14, hash_file('sha256', $path), 'text/plain');
        try {
            $ingestion->ingest($job, $download, $source->getConnection()->getServiceClientId()->value);
            self::fail('Cancelled import must stop before extraction.');
        } catch (DomainException) {
            self::assertSame(\Microsoft\Domain\ValueObjects\SharePointImportState::CANCELLED, $job->getState());
            self::assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) { unlink($path); }
        }
    }

    public function testRevocationDuringExtractionStopsBeforeRemoteIngestion(): void
    {
        [$source, , , , $provenance, , , , $em] = $this->fixture();
        $job = $this->job($source);
        $job->beginDownload();
        $reader = $this->createMock(\Ai\Infrastructure\Services\DocumentReader\DocumentReader::class);
        $reader->method('read')->willReturnCallback(static function () use ($source): string {
            $source->getBinding()->revoke();
            return 'Extracted document.';
        });
        $provenance->expects(self::never())->method('add');
        $ingestion = new SharePointRagIngestionService(
            $this->createMock(\Microsoft\Application\Import\SharePointMalwareScannerInterface::class),
            new SharePointImportPolicy(), $reader, $provenance,
            (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor(), $em);
        $path = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-test-');
        file_put_contents($path, 'Test document.');
        $download = new \Microsoft\Application\Import\SharePointContentDownload($path, 14, hash_file('sha256', $path), 'text/plain');
        try {
            $ingestion->ingest($job, $download, $source->getConnection()->getServiceClientId()->value);
            self::fail('Revoked source must stop before remote indexing.');
        } catch (GraphClientException $error) {
            self::assertSame('SHAREPOINT_SOURCE_ACCESS_REQUIRED', $error->publicCode);
            self::assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) { unlink($path); }
        }
    }


    /** @dataProvider resumedWriteFailures */
    public function testResumedUploadPersistsItsFailureInsteadOfRemainingRunning(\Throwable $failure, string $expected): void
    {
        [$source] = $this->fixture();
        $binding = $source->getBinding();
        $actor = $source->getWorkspace()->getOwner();
        $file = new \Dataset\Domain\Entities\FileUnitEntity(new \File\Domain\Entities\FileEntity(
            new \File\Domain\ValueObjects\Storage('private'),
            new \File\Domain\ValueObjects\ObjectKey('sharepoint-test.txt'),
            new \File\Domain\ValueObjects\Url(),
            new \File\Domain\ValueObjects\Size(5),
        ));
        $file->setOwner($source->getWorkspace(), $actor);
        $operation = new \Microsoft\Domain\Entities\SharePointWriteOperationEntity($binding, $actor,
            \Microsoft\Domain\ValueObjects\SharePointWriteAction::UPLOAD_FILE, 'root', 'file.txt',
            'write-resume:0123456789abcdef', $file, hash('sha256', 'hello'), 'text/plain', 5);
        $operation->authorize();
        $operation->start();
        $operations = $this->createMock(\Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface::class);
        $operations->method('findForWorkspaceAndIdempotency')->willReturn($operation);
        $adapter = $this->createMock(\Microsoft\Application\Write\SharePointWriteAdapterInterface::class);
        $adapter->expects(self::once())->method('upload')->willThrowException($failure);
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willReturn($this->item('root', true));
        $private = $this->createMock(\Shared\Infrastructure\FileSystem\PrivateStorageInterface::class);
        $private->method('readStream')->willReturnCallback(static function () {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, 'hello');
            rewind($stream);
            return $stream;
        });
        $links = $this->createMock(\WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface::class);
        foreach (['filterByFolder', 'filterByType', 'filterByResource'] as $method) {
            $links->method($method)->willReturnSelf();
        }
        $links->method('count')->willReturn(1);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $writes = new \Microsoft\Application\Write\SharePointWriteService(
            new \Microsoft\Application\Write\SharePointWritePolicy(
                $this->createMock(\Microsoft\Application\Graph\GraphCapabilityGateInterface::class), $browser),
            $adapter, $this->createMock(\Microsoft\Domain\Repositories\SharePointWriteConfirmationRepositoryInterface::class),
            $operations, $private, $this->createMock(\Shared\Infrastructure\FileSystem\CdnInterface::class), $links, $em);
        $tenant = $source->getConnection();
        $context = new GraphSecurityContext($source->getWorkspace()->getId(), $tenant->getId(), $tenant->getTenantId(),
            $tenant->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'test',
            new \Microsoft\Domain\ValueObjects\MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'));
        $result = $writes->upload($actor, $binding, $context, $file, 'already-consumed', 'root',
            'file.txt', 'text/plain', $operation->getIdempotencyKey());
        self::assertSame($operation, $result);
        self::assertSame($expected, $operation->getState()->value);
    }

    public static function resumedWriteFailures(): iterable
    {
        yield 'ambiguous write' => [new \Microsoft\Application\Graph\GraphUnknownOutcomeException(), 'unknown_outcome'];
        yield 'conflict' => [new GraphClientException('GRAPH_CONFLICT', 'Already exists.', 409), 'conflict'];
        yield 'denied' => [new GraphClientException('GRAPH_ACCESS_DENIED', 'Denied.', 403), 'failed'];
    }


    public function testUnavailableTemporalDoesNotHoldCronForTheWholePendingBatch(): void
    {
        if (!extension_loaded('grpc')) { self::markTestSkipped('gRPC extension required.'); }
        [$source, , , $imports, , $jobs, , , $em] = $this->fixture();
        $job = $this->job($source);
        $keys = ['SHAREPOINT_IMPORT_ORCHESTRATOR', 'SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS', 'TEMPORAL_ADDRESS'];
        $previous = array_intersect_key($_ENV, array_flip($keys));
        // Reserve a local port without listening, so no real workflow can start.
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        self::assertIsResource($socket);
        $_ENV['TEMPORAL_ADDRESS'] = stream_socket_get_name($socket, false);
        $_ENV['SHAREPOINT_IMPORT_ORCHESTRATOR'] = 'temporal';
        $_ENV['SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS'] = (string) $source->getWorkspace()->getId();
        $jobs->method('listProcessable')->willReturn(array_fill(0, 100, $job));
        $jobs->expects(self::never())->method('findProcessable');
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('sharepoint_import_orchestrator_unavailable', self::callback(static fn(array $context) => $context['code'] === 'TEMPORAL_SUBMISSION_UNAVAILABLE'));
        $listener = new \Microsoft\Infrastructure\Listeners\ProcessSharePointImports($jobs,
            new \Microsoft\Infrastructure\Commands\ProcessSharePointImportCommand($jobs, $imports, $em), $em, logger: $logger);
        $start = microtime(true);
        try {
            $listener(new \Cron\Domain\Events\CronEvent());
            self::assertLessThan(8, microtime(true) - $start);
            self::assertSame('queued', $job->getState()->value);
        } finally {
            fclose($socket);
            foreach ($keys as $key) { unset($_ENV[$key]); }
            $_ENV = $previous + $_ENV;
        }
    }
    public function testStandardCronStillProcessesAWorkspaceLeftInTemporalPilotConfiguration(): void
    {
        [$source, , , $imports, , $jobs, , , $em] = $this->fixture();
        $job = $this->job($source);
        $keys = ['SHAREPOINT_IMPORT_ORCHESTRATOR', 'SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS'];
        $previous = array_intersect_key($_ENV, array_flip($keys));
        $_ENV['SHAREPOINT_IMPORT_ORCHESTRATOR'] = 'standard';
        $_ENV['SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS'] = (string) $source->getWorkspace()->getId();
        $jobs->method('listProcessable')->willReturn([$job]);
        $jobs->expects(self::once())->method('findProcessable')->willReturn(null);
        $listener = new \Microsoft\Infrastructure\Listeners\ProcessSharePointImports($jobs,
            new \Microsoft\Infrastructure\Commands\ProcessSharePointImportCommand($jobs, $imports, $em), $em);
        try {
            $listener(new \Cron\Domain\Events\CronEvent());
        } finally {
            foreach ($keys as $key) { unset($_ENV[$key]); }
            $_ENV = $previous + $_ENV;
        }
    }

    public function testSharedHostingBatchStopsAtConfiguredImportCount(): void
    {
        [$source, , , $imports, , $jobs, , , $em] = $this->fixture();
        [$second] = $this->fixture();
        [$third] = $this->fixture();
        $keys = ['SHAREPOINT_IMPORT_ORCHESTRATOR', 'SHAREPOINT_IMPORT_BATCH_SIZE'];
        $previous = array_intersect_key($_ENV, array_flip($keys));
        $_ENV['SHAREPOINT_IMPORT_ORCHESTRATOR'] = 'standard';
        $_ENV['SHAREPOINT_IMPORT_BATCH_SIZE'] = '1';
        $jobs->method('listProcessable')->willReturn([$this->job($source), $this->job($second), $this->job($third)]);
        $jobs->expects(self::once())->method('findProcessable')->willReturn(null);
        $listener = new \Microsoft\Infrastructure\Listeners\ProcessSharePointImports($jobs,
            new \Microsoft\Infrastructure\Commands\ProcessSharePointImportCommand($jobs, $imports, $em), $em);
        try {
            $listener(new \Cron\Domain\Events\CronEvent());
        } finally {
            foreach ($keys as $key) { unset($_ENV[$key]); }
            $_ENV = $previous + $_ENV;
        }
    }

    /** @dataProvider remoteCompletionStates */
    public function testTemporalCompletesOnlyFromAuthoritativeRemoteState(?string $remoteState, string $expected): void
    {
        [$source, , , $imports, , $jobs, , , $em, $documents] = $this->fixture();
        $job = $this->job($source);
        $job->beginDownload();
        $job->recordDownload(14);
        $job->beginExtraction();
        $job->beginIndexing();
        $job->succeed(null, $this->record($source));
        $jobs->method('findById')->willReturn($job);
        $observed = \Rag\Domain\ValueObjects\RagDocumentStatus::INDEXING;
        $remote = null;
        if ($remoteState !== null) {
            $remote = $this->createMock(\Rag\Domain\Entities\RagRemoteDocumentEntity::class);
            $remote->method('getStatus')->willReturnCallback(static function () use (&$observed) { return $observed; });
        }
        $documents->expects(self::once())->method('findForProvenance')->with($job->getWorkspace()->getId(), $job->getProvenance()->getId())->willReturn($remote);
        $em->method('refresh')->willReturnCallback(static function ($entity) use ($remote, $remoteState, &$observed): void {
            if ($remote !== null && $entity === $remote) {
                $observed = \Rag\Domain\ValueObjects\RagDocumentStatus::from($remoteState);
            }
        });
        $activity = new \Microsoft\Infrastructure\Temporal\SharePointImportActivity(
            new \Microsoft\Infrastructure\Commands\ProcessSharePointImportCommand($jobs, $imports, $em),
            $jobs, $documents, $em);
        \Temporal\Activity::setCurrentContext($this->createMock(\Temporal\Activity\ActivityContextInterface::class));
        try {
            $result = $activity->process(new \Microsoft\Infrastructure\Temporal\SharePointImportWorkflowInput((string) $job->getId()));
            self::assertSame($expected, $result->state);
        } finally {
            \Temporal\Activity::setCurrentContext(null);
        }
    }

    public static function remoteCompletionStates(): iterable
    {
        yield 'ready after remote refresh' => ['ready', 'succeeded'];
        yield 'missing remote document' => [null, 'failed'];
        yield 'provider failure' => ['failed', 'failed'];
        yield 'still indexing' => ['indexing', 'indexing'];
        yield 'deleted source' => ['deleted', 'cancelled'];
        yield 'superseded version' => ['stale', 'cancelled'];
    }


    public function testAnotherVersionOfTheSameDriveItemWaitsWithoutDownloadingOrConsumingAnAttempt(): void
    {
        [$source, , , $imports, , $jobs, , $content] = $this->fixture();
        $job = $this->job($source);
        $jobs->expects(self::once())->method('hasProcessingForDriveItem')->with(
            $source->getWorkspace()->getId(), $source->getBinding()->getDrive()->getId(), 'file', $job->getId(),
        )->willReturn(true);
        $content->expects(self::never())->method('download');
        try {
            $imports->process($job, $this->context($source));
            self::fail('Concurrent versions must not download together.');
        } catch (DomainException) {
            self::assertSame(\Microsoft\Domain\ValueObjects\SharePointImportState::QUEUED, $job->getState());
            self::assertSame(0, $job->getAttemptCount());
        }
    }

    public function testVersionChangedDuringExtractionNeverCreatesProvenanceOrSubmitsRag(): void
    {
        [$source, , , $imports, $provenance, , , $content, $em] = $this->fixture();
        $browser = $this->createMock(SharePointBrowserInterface::class);
        (new ReflectionClass($imports))->getProperty('browser')->setValue($imports, $browser);
        $job = $this->job($source);
        $changed = false;
        $reader = $this->createMock(\Ai\Infrastructure\Services\DocumentReader\DocumentReader::class);
        $reader->method('read')->willReturnCallback(static function () use (&$changed): string {
            $changed = true;
            return 'Old version extracted slowly.';
        });
        $browser->expects(self::exactly(2))->method('itemWithinRoot')->willReturnCallback(
            static function () use (&$changed): SharePointItem {
                return new SharePointItem('file', 'file.txt', false, 14, $changed ? 'new-etag' : 'etag',
                    null, null, 'https://tenant.sharepoint.com/sites/team/file', 'root', 'text/plain');
            },
        );
        $provenance->expects(self::never())->method('add');
        $ingestion = new SharePointRagIngestionService(
            $this->createMock(\Microsoft\Application\Import\SharePointMalwareScannerInterface::class),
            new SharePointImportPolicy(), $reader, $provenance,
            (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor(), $em);
        (new ReflectionClass($imports))->getProperty('ingestion')->setValue($imports, $ingestion);
        $path = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-test-');
        file_put_contents($path, 'Test document.');
        $content->method('download')->willReturn(new \Microsoft\Application\Import\SharePointContentDownload(
            $path, 14, hash_file('sha256', $path), 'text/plain'));
        try {
            $imports->process($job, $this->context($source));
            self::fail('The old version must not reach RAG.');
        } catch (GraphClientException $error) {
            self::assertSame('SHAREPOINT_SOURCE_CHANGED', $error->publicCode);
            self::assertSame('SHAREPOINT_SOURCE_CHANGED', $job->getErrorCode());
            self::assertSame(\Microsoft\Domain\ValueObjects\SharePointImportState::FAILED, $job->getState());
            self::assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) { unlink($path); }
        }
    }


    public function testMissingFromEnumerationDoesNotDeleteADocumentStillPresentInSharePoint(): void
    {
        [$source, $browser, $sync, , $provenance] = $this->fixture();
        $record = $this->record($source);
        $provenance->method('listForBinding')->willReturn([$record]);
        $browser->method('children')->willReturn(new SharePointPage([], null, 'test'));
        $sync->synchronize($source);
        self::assertSame(SharePointProvenanceState::CURRENT, $record->getState());
        self::assertSame(0, json_decode($source->getSyncCursor(), true)['progress']['deleted']);
    }

    public function testDeletionReconciliationRequiresAnAuthoritativeNotFoundResponse(): void
    {
        [$source, $browser, $sync, , $provenance] = $this->fixture();
        $record = $this->record($source);
        $provenance->method('listForBinding')->willReturn([$record]);
        $browser->method('children')->willReturn(new SharePointPage([], null, 'test'));
        $browser->method('itemWithinRoot')->willThrowException(new GraphClientException('GRAPH_NOT_FOUND', 'Gone.', 404));
        $sync->synchronize($source);
        self::assertSame(SharePointProvenanceState::SOURCE_MISSING, $record->getState());
        self::assertSame(1, json_decode($source->getSyncCursor(), true)['progress']['deleted']);
    }

    public function testUsableCorpusWithFailedImportsIsExplicitlyPartial(): void
    {
        [$source, , , , , $jobs, $status, , , $remote] = $this->fixture();
        $job = $this->job($source);
        $job->fail('IMPORT_NO_EXTRACTABLE_TEXT');
        $jobs->method('listForBinding')->willReturn([$job]);
        $document = $this->createMock(\Rag\Domain\Entities\RagRemoteDocumentEntity::class);
        $document->method('getStatus')->willReturn(\Rag\Domain\ValueObjects\RagDocumentStatus::READY);
        $remote->method('listForBinding')->willReturn([$document]);
        $source->markPreparing(json_encode(['version'=>1, 'discovery_complete'=>true, 'progress'=>[]]));
        $snapshot = $status->snapshot($source);
        self::assertSame('available', $snapshot['state']);
        self::assertSame('SOURCE_PARTIAL', $snapshot['reason']);
        self::assertSame(['IMPORT_NO_EXTRACTABLE_TEXT'=>1], $snapshot['failure_counts']);
        self::assertSame('review_files', $snapshot['action']);
        $source->markPreparing(json_encode(['version'=>1, 'discovery_complete'=>true, 'progress'=>['failed'=>1526]]));
        $snapshot = $status->snapshot($source);
        self::assertSame(1527, $snapshot['progress']['failed']);
        self::assertSame(['DISCOVERY_FAILED'=>1526, 'IMPORT_NO_EXTRACTABLE_TEXT'=>1], $snapshot['failure_counts']);
    }

    private function job(SharePointSourceScopeEntity $source): SharePointImportJobEntity
    {
        return new SharePointImportJobEntity($source->getBinding(), $source->getWorkspace()->getOwner(),
            'file', 'etag', 'file.txt', 'text/plain', 14, 'https://tenant.sharepoint.com/sites/team/Documents/file',
            null, null, 'import-test:0123456789abcdef');
    }


    /** @dataProvider processingFreshness */
    public function testOldProcessingCannotHideAMissingScheduler(string $age, string $expected): void
    {
        [$source, , , , , , $status, , , $remote] = $this->fixture(false);
        $document = $this->createMock(\Rag\Domain\Entities\RagRemoteDocumentEntity::class);
        $document->method('getStatus')->willReturn(\Rag\Domain\ValueObjects\RagDocumentStatus::INDEXING);
        $document->method('getUpdatedAt')->willReturn(new \DateTimeImmutable($age));
        $remote->method('listForBinding')->willReturn([$document]);
        $source->markPreparing(json_encode(['version' => 1, 'discovery_complete' => true, 'progress' => []]));
        self::assertSame($expected, $status->snapshot($source)['state']);
    }

    public static function processingFreshness(): iterable
    {
        yield 'stale remote operation' => ['-1 hour', 'interrupted'];
        yield 'recent long import' => ['-5 minutes', 'preparing'];
    }

    /** @dataProvider staleDownloadOutcomes */
    public function testOldDownloadCannotAdvanceOrFailNewAttempt(bool $throws): void
    {
        [$source, , , $imports, , , , $content] = $this->fixture();
        $job = $this->job($source);
        $path = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-attempt-');
        file_put_contents($path, 'Test document.');
        $content->method('download')->willReturnCallback(static function () use ($job, $path, $throws) {
            $job->recoverInterrupted(new \DateTimeImmutable('-1 minute'));
            $job->beginDownload();
            if ($throws) { throw new GraphClientException('GRAPH_UNAVAILABLE', 'Old request failed.'); }
            return new \Microsoft\Application\Import\SharePointContentDownload($path, 14, hash_file('sha256', $path), 'text/plain');
        });
        try {
            $imports->process($job, $this->context($source));
            self::fail('An old attempt must stop.');
        } catch (DomainException|GraphClientException) {
            self::assertSame(2, $job->getAttemptCount());
            self::assertSame('downloading', $job->getState()->value);
            self::assertSame('WORKER_INTERRUPTED', $job->getErrorCode());
        } finally { if (is_file($path)) { unlink($path); } }
    }

    public static function staleDownloadOutcomes(): iterable
    {
        yield 'old success' => [false];
        yield 'old failure' => [true];
    }

    public function testOldFailureCannotOverwriteRecoveryBeforeNextAttemptStarts(): void
    {
        [$source, , , $imports, , , , $content] = $this->fixture();
        $job = $this->job($source);
        $content->method('download')->willReturnCallback(static function () use ($job): never {
            $job->recoverInterrupted(new \DateTimeImmutable());
            throw new GraphClientException('GRAPH_UNAVAILABLE', 'Old request failed.');
        });
        try { $imports->process($job, $this->context($source)); self::fail('Old failure must propagate.'); }
        catch (GraphClientException) {
            self::assertSame(1, $job->getAttemptCount());
            self::assertSame('retry_wait', $job->getState()->value);
            self::assertSame('WORKER_INTERRUPTED', $job->getErrorCode());
        }
    }

    public function testRecoveryRechecksPersistedTimestampAndState(): void
    {
        [$source, , , $imports, , , , , $em] = $this->fixture();
        $job = $this->job($source); $job->beginDownload();
        (new \ReflectionProperty($job, 'updatedAt'))->setValue($job, new \DateTimeImmutable('-1 hour'));
        $em->method('refresh')->willReturnCallback(static function ($entity, $mode = null) use ($job): void {
            if ($entity === $job) { $job->recordDownload(14); }
        });
        self::assertFalse($imports->recoverInterrupted($job, new \DateTimeImmutable(), new \DateTimeImmutable('-25 minutes')));
        self::assertSame('scanning', $job->getState()->value);
        self::assertNull($job->getErrorCode());
    }

    public function testNewAttemptDuringExtractionDoesNotPublishOldText(): void
    {
        [$source, , , , $provenance, , , , $em] = $this->fixture();
        $job = $this->job($source); $job->beginDownload();
        $reader = $this->createMock(\Ai\Infrastructure\Services\DocumentReader\DocumentReader::class);
        $reader->method('read')->willReturnCallback(static function () use ($job): string {
            $job->recoverInterrupted(new \DateTimeImmutable('-1 minute')); $job->beginDownload();
            $job->recordDownload(14); $job->beginExtraction();
            return 'Old extracted text.';
        });
        $provenance->expects(self::never())->method('add');
        $ingestion = new SharePointRagIngestionService($this->createMock(\Microsoft\Application\Import\SharePointMalwareScannerInterface::class),
            new SharePointImportPolicy(), $reader, $provenance, (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor(), $em);
        $path = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-attempt-'); file_put_contents($path, 'Test document.');
        try {
            $ingestion->ingest($job, new \Microsoft\Application\Import\SharePointContentDownload($path,14,hash_file('sha256',$path),'text/plain'),
                $source->getConnection()->getServiceClientId()->value);
            self::fail('Old extracted content must not be published.');
        } catch (DomainException) {
            self::assertSame(2, $job->getAttemptCount());
            self::assertSame('extracting', $job->getState()->value);
            self::assertSame('WORKER_INTERRUPTED', $job->getErrorCode());
            self::assertFileDoesNotExist($path);
        }
    }

    /** @dataProvider providerRaces */
    public function testProviderReturnCannotOverwriteCancellationOrNewAttempt(bool $newAttempt): void
    {
        [$source, $browser, , , $provenance, $jobs, , $content, $em] = $this->fixture();
        $job = $this->job($source); $document = null; $newRecord = null; $newOperation = null; $imports = null;
        $connection = new RagWorkspaceConnectionEntity($source->getWorkspace()); $connection->configure(true, ['context_api'=>true]);
        $assistant = new \Rag\Domain\Entities\RagAssistantBindingEntity($connection, 'avw-attempt-test', 'https://prod-1-data.ke.pinecone.io'); $assistant->markReady();
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class); $connections->method('findForWorkspace')->willReturn($connection);
        $assistants = $this->createMock(\Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface::class); $assistants->method('findForWorkspace')->willReturn($assistant);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('add')->willReturnCallback(static function ($value) use (&$document): void { $document=$value; });
        $documents->method('findForWorkspaceItem')->willReturnCallback(static fn()=>$document);
        $documents->method('findForProvenance')->willReturnCallback(static function ($workspace, $id) use (&$document) { return $document?->getProvenance()->getId()->equals($id) ? $document : null; });
        $provider = $this->createMock(\Rag\Application\Contracts\ManagedRagProviderInterface::class);
        $provider->expects(self::never())->method('deleteFile');
        $provider->expects(self::once())->method('upsertFile')->willReturnCallback(function () use ($source,$job,$newAttempt,$assistant,&$document,&$imports,&$newRecord,&$newOperation) {
            self::assertSame('indexing', $job->getState()->value);
            self::assertSame($document->getProvenance(), $job->getProvenance(), 'Cancellation must see a durably attached attempt provenance before provider I/O.');
            if ($newAttempt) {
                (new \ReflectionProperty($job,'updatedAt'))->setValue($job,new \DateTimeImmutable('-1 hour'));
                self::assertTrue($imports->recoverInterrupted($job,new \DateTimeImmutable('-1 minute'),new \DateTimeImmutable('-25 minutes')));
                $job->beginDownload();$job->recordDownload(14);$job->beginExtraction();$job->beginIndexing();
                $newRecord=$this->record($source);$job->attachAttemptProvenance($newRecord,$job->getAttemptCount());
                $document->replaceSource($newRecord,\Rag\Domain\ValueObjects\RagClassification::INTERNAL);
                $newOperation=new \Rag\Domain\Entities\RagRemoteOperationEntity($assistant,\Rag\Domain\ValueObjects\RagOperationType::UPSERT_FILE,'pc-upsert:new-attempt',$document);
            } else { $imports->cancel($source->getWorkspace()->getOwner(),$job); }
            return new \Rag\Application\Contracts\RagProviderOperation('old-provider-operation','upload_file','completed',$document->getProviderFileId());
        });
        $managed = new ManagedRagIngestionService($provider,$connections,$assistants,$documents,
            $this->createMock(\Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface::class),new OpaqueRagReferenceService(true),$em);
        $reader = $this->createMock(\Ai\Infrastructure\Services\DocumentReader\DocumentReader::class);$reader->method('read')->willReturn('Test document.');
        $ingestion = new SharePointRagIngestionService($this->createMock(\Microsoft\Application\Import\SharePointMalwareScannerInterface::class),new SharePointImportPolicy(),$reader,$provenance,$managed,$em);
        $imports = new SharePointImportService($browser,new SharePointImportPolicy(),$jobs,$provenance,new SharePointImportQuota($jobs),$content,$ingestion,$managed,$documents,$em);
        $path=(new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('sp-provider-race-');file_put_contents($path,'Test document.');
        $content->method('download')->willReturn(new \Microsoft\Application\Import\SharePointContentDownload($path,14,hash_file('sha256',$path),'text/plain'));
        try { $imports->process($job,$this->context($source));self::fail('Old provider completion must not publish.'); }
        catch (DomainException) {
            self::assertFileDoesNotExist($path);
            self::assertSame($newAttempt?'indexing':'cancelled',$job->getState()->value);
            self::assertSame($newAttempt?2:1,$job->getAttemptCount());
            if($newAttempt){self::assertSame($newRecord,$document->getProvenance());self::assertSame(SharePointProvenanceState::CURRENT,$newRecord->getState());self::assertTrue($newOperation->controlsDocument());$newOperation->complete();self::assertSame('ready',$document->getStatus()->value);}
            else {self::assertSame('stale',$document->getStatus()->value);self::assertSame(SharePointProvenanceState::DELETED_LOCAL,$job->getProvenance()->getState());}
        } finally {if(is_file($path))unlink($path);}
    }

    public static function providerRaces(): iterable
    {
        yield 'cancel during upload' => [false];
        yield 'new attempt during upload' => [true];
    }
    /**
     * Until 02/10 only IMPORT_FAILED was ever retried: a scanner outage or a
     * provider failure kept a document out of AX BRAIN until it was edited.
     */
    public function testAFailureNotCausedByTheFileIsRetriedHourlyButAContentRefusalIsNot(): void
    {
        [$source, , , $imports, , $jobs] = $this->fixture();
        $binding = $source->getBinding();
        $actor = $source->getWorkspace()->getOwner();
        $job = new SharePointImportJobEntity($binding, $actor, 'file', 'etag', 'file.txt', 'text/plain', 20,
            'https://tenant.sharepoint.com/sites/team/Documents/file', null, null, 'import:retry-rule-01');
        $jobs->method('findForWorkspaceAndIdempotency')->willReturn($job);
        $settle = static fn (string $age) => (new \ReflectionProperty($job, 'updatedAt'))->setValue($job, new \DateTimeImmutable($age));

        $job->beginDownload();
        $job->fail('IMPORT_SCANNER_UNAVAILABLE');
        $settle('-5 minutes');
        $imports->request($actor, $binding, $this->context($source), 'file', 'etag', 'import:retry-rule-01');
        self::assertSame(SharePointImportState::FAILED, $job->getState(), 'not before an hour');

        $settle('-2 hours');
        $imports->request($actor, $binding, $this->context($source), 'file', 'etag', 'import:retry-rule-01');
        self::assertSame(SharePointImportState::QUEUED, $job->getState());
        self::assertSame(0, $job->getAttemptCount());

        $job->beginDownload();
        $job->fail('IMPORT_NO_EXTRACTABLE_TEXT');
        $settle('-2 hours');
        $imports->request($actor, $binding, $this->context($source), 'file', 'etag', 'import:retry-rule-01');
        self::assertSame(SharePointImportState::FAILED, $job->getState(), 'the same file would fail the same way');
    }

    private function fixture(bool $schedulerHealthy = true): array
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $tenant = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $tenant->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $tenant->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity($workspace, $tenant, 'tenant.sharepoint.com,site,web', 'https://tenant.sharepoint.com/sites/team', $urls);
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'root');
        $binding = new SharePointBindingEntity(new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Documents'), $site, $drive, 'root', '/');
        $source = new SharePointSourceScopeEntity($binding, 'Documents');

        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willReturnCallback(fn($context, $drive, string $id) => $this->item($id));
        $jobs = $this->createMock(SharePointImportJobRepositoryInterface::class);
        $provenance = $this->createMock(SharePointDocumentProvenanceRepositoryInterface::class);
        $remote = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn(callable $work) => $work());
        $content = $this->createMock(SharePointContentReaderInterface::class);
        // These dependencies are intentionally unreachable in discovery/freshness tests.
        $managed = (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor();
        $imports = new SharePointImportService($browser, new SharePointImportPolicy(), $jobs, $provenance,
            new SharePointImportQuota($jobs), $content,
            (new ReflectionClass(SharePointRagIngestionService::class))->newInstanceWithoutConstructor(),
            $managed, $remote, $em);
        $rag = new RagWorkspaceConnectionEntity($workspace);
        $rag->configure(true, ['context_api' => true, 'sharepoint_effective_access_v2' => true]);
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($rag);
        $credentials = $this->createMock(RagProviderCredentialProviderInterface::class);
        $credentials->method('keyFingerprint')->willReturn('test-fingerprint');
        $platform = new RagPlatformReadinessService($credentials, new OpaqueRagReferenceService(true), $connections);
        $options = $this->createMock(OptionRepositoryInterface::class);
        $options->method('ofKey')->willReturn(new OptionEntity(new Key('cron'), new Value(json_encode(['last_run' => $schedulerHealthy ? time() : time() - 3600]))));
        $status = new SharePointSourceStatusService($jobs, $remote, new SchedulerHealthProbe($options), $platform);
        $sync = new SharePointSourceSynchronizationService($browser, $imports, $provenance, $managed, $platform, $status, $em);
        return [$source, $browser, $sync, $imports, $provenance, $jobs, $status, $content, $em, $remote];
    }

    private function item(string $id, bool $folder = false): SharePointItem
    {
        return new SharePointItem($id, $id . '.txt', $folder, 20, 'etag', null, null,
            'https://tenant.sharepoint.com/sites/team/Documents/' . $id, 'root', 'text/plain');
    }

    private function record(SharePointSourceScopeEntity $source): SharePointDocumentProvenanceEntity
    {
        return new SharePointDocumentProvenanceEntity($source->getBinding(), null, null, 'file',
            'https://tenant.sharepoint.com/sites/team/Documents/file', 'etag', null, str_repeat('a', 64),
            20, 'text/plain', null, $source->getConnection()->getServiceClientId()->value, 1);
    }

    private function context(SharePointSourceScopeEntity $source): GraphSecurityContext
    {
        $connection = $source->getConnection();
        return new GraphSecurityContext($source->getWorkspace()->getId(), $connection->getId(),
            $connection->getTenantId(), $connection->getServiceClientId(), GraphAccessMode::SERVICE, 'test');
    }
}

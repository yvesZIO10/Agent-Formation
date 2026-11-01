<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use DomainException;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;

final class SharePointImportJobTest extends TestCase
{
    public function testStateMachineIsExplicitAndCancellationIsTerminal(): void
    {
        [$binding, $actor] = $this->fixture();
        $job = new SharePointImportJobEntity(
            $binding,
            $actor,
            'item-id',
            'etag-1',
            'report.pdf',
            'application/pdf',
            100,
            'https://tenant.sharepoint.com/sites/team/Documents/report.pdf',
            'ctag-1',
            null,
            'import:0123456789abcdef',
        );
        self::assertSame(SharePointImportState::QUEUED, $job->getState());
        $job->beginDownload();
        $job->recordDownload(100);
        $job->beginExtraction();
        $job->beginIndexing();
        self::assertSame(SharePointImportState::INDEXING, $job->getState());

        $cancelled = new SharePointImportJobEntity(
            $binding,
            $actor,
            'other',
            null,
            'notes.txt',
            'text/plain',
            10,
            'https://tenant.sharepoint.com/sites/team/Documents/notes.txt',
            null,
            null,
            'import:fedcba9876543210',
        );
        $cancelled->cancel();
        $cancelled->fail('LATE_FAILURE');
        self::assertSame(SharePointImportState::CANCELLED, $cancelled->getState());
    }

    public function testFailedImportCannotBeReclassifiedAsCancelled(): void
    {
        [$binding, $actor] = $this->fixture();
        $job = new SharePointImportJobEntity(
            $binding,
            $actor,
            'item-failed',
            null,
            'failed.pdf',
            'application/pdf',
            100,
            'https://tenant.sharepoint.com/sites/team/Documents/failed.pdf',
            null,
            null,
            'import:failed0123456789',
        );
        $job->fail('IMPORT_FAILED');
        $this->expectException(DomainException::class);
        $job->cancel();
    }

    public function testRetryBudgetUsesBackoffAndEndsInDeadLetter(): void
    {
        [$binding, $actor] = $this->fixture();
        $job = new SharePointImportJobEntity(
            $binding,
            $actor,
            'item-retry',
            'etag',
            'retry.pdf',
            'application/pdf',
            100,
            'https://tenant.sharepoint.com/sites/team/Documents/retry.pdf',
            null,
            null,
            'import:retry0123456789',
        );
        $now = new DateTimeImmutable('2026-08-12T12:00:00Z');

        for ($attempt = 1; $attempt <= SharePointImportJobEntity::MAX_ATTEMPTS; $attempt++) {
            $job->beginDownload();
            $job->retryLater('GRAPH_UNAVAILABLE', $now);
            if ($attempt < SharePointImportJobEntity::MAX_ATTEMPTS) {
                self::assertSame(SharePointImportState::RETRY_WAIT, $job->getState());
                self::assertFalse($job->isReadyForRetry($now));
                $now = $now->modify('+20 minutes');
                self::assertTrue($job->isReadyForRetry($now));
            }
        }

        self::assertSame(SharePointImportState::FAILED, $job->getState());
        self::assertSame('DEAD_LETTER', $job->getErrorCode());
        self::assertSame(SharePointImportJobEntity::MAX_ATTEMPTS, $job->getAttemptCount());
    }

    public function testInterruptedWorkerIsRecoveredIntoRetryWait(): void
    {
        [$binding, $actor] = $this->fixture();
        $job = new SharePointImportJobEntity(
            $binding,
            $actor,
            'item-interrupted',
            null,
            'interrupted.pdf',
            'application/pdf',
            100,
            'https://tenant.sharepoint.com/sites/team/Documents/interrupted.pdf',
            null,
            null,
            'import:interrupted012345',
        );
        $job->beginDownload();
        $job->recordDownload(100);
        $job->recoverInterrupted(new DateTimeImmutable('2026-08-12T12:00:00Z'));

        self::assertSame(SharePointImportState::RETRY_WAIT, $job->getState());
        self::assertSame('WORKER_INTERRUPTED', $job->getErrorCode());
    }

    public function testAFinishedImportStartsAFreshAttemptCycleWhenRequeued(): void
    {
        [$binding, $actor] = $this->fixture();
        $job = new SharePointImportJobEntity(
            $binding, $actor, 'item-retry', null, 'retry.pdf', 'application/pdf', 100,
            'https://tenant.sharepoint.com/sites/team/Documents/retry.pdf', null, null,
            'import:retry01234567',
        );
        $job->beginDownload();
        $job->fail('IMPORT_SCANNER_UNAVAILABLE');
        self::assertSame(1, $job->getAttemptCount());

        $job->requeue();

        self::assertSame(SharePointImportState::QUEUED, $job->getState());
        self::assertNull($job->getErrorCode());
        self::assertSame(0, $job->getAttemptCount());

        $this->expectException(DomainException::class);
        $job->requeue();
    }

    public function testCompletedImportCanBeRedownloadedAfterManagedKnowledgeFailure(): void
    {
        [$binding, $actor] = $this->fixture();
        $job = new SharePointImportJobEntity(
            $binding, $actor, 'item-managed', 'etag-managed', 'managed.pdf', 'application/pdf', 100,
            'https://tenant.sharepoint.com/sites/team/Documents/managed.pdf', null, null,
            'import:managed012345',
        );
        $job->beginDownload();
        $job->recordDownload(100);
        $job->beginExtraction();
        $job->beginIndexing();
        $record = new SharePointDocumentProvenanceEntity(
            $binding,
            null,
            $actor,
            'item-managed',
            'https://tenant.sharepoint.com/sites/team/Documents/managed.pdf',
            'etag-managed',
            null,
            hash('sha256', 'managed'),
            100,
            'application/pdf',
            null,
            'application-id',
            1,
            null,
            sourceName: 'managed.pdf',
        );
        $job->succeed(null, $record);
        $job->requeue();

        self::assertSame(SharePointImportState::QUEUED, $job->getState());
        self::assertNull($job->getErrorCode());
    }

    /** @return array{SharePointBindingEntity,UserEntity} */
    private function fixture(): array
    {
        $actor = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $actor->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity($workspace, $connection, 'tenant.sharepoint.com,site,web', 'https://tenant.sharepoint.com/sites/team', $urls);
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'root-id');
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client', $actor);
        return [new SharePointBindingEntity($folder, $site, $drive, 'root-id', '/'), $actor];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Operations;

use Cron\Domain\Events\CronEvent;
use PHPUnit\Framework\TestCase;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Services\EvidenceRetentionService;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Infrastructure\Listeners\PurgeExpiredWatchEvidence;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineArtifactRetentionService;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineArtifactStore;

final class WatchRetentionCronTest extends TestCase
{
    public function testCronPurgesRawEvidenceAndExpiredMetadataEvenWhenFeatureIsDisabled(): void
    {
        $documents = $this->createMock(WatchDocumentRepositoryInterface::class);
        $documents->expects(self::once())
            ->method('evidenceExpiredBefore')
            ->with(self::isInstanceOf(\DateTimeImmutable::class), 1000)
            ->willReturn(new \ArrayIterator([]));
        $documents->expects(self::once())
            ->method('purgeMetadataExpiredBefore')
            ->with(self::isInstanceOf(\DateTimeImmutable::class), 1000)
            ->willReturn(0);
        $documents->expects(self::never())->method('flush');

        $listener = new PurgeExpiredWatchEvidence(
            new EvidenceRetentionService($documents, $this->createMock(EvidenceStorageInterface::class)),
            $this->pipelineRetention([]),
        );
        $listener(new CronEvent());
    }

    public function testTerminalPipelineArtifactsExpireAfterTwentyFourMonths(): void
    {
        $run = new \Watch\Domain\Entities\WatchRunEntity(
            $this->createMock(\Watch\Domain\Entities\WatchEntity::class),
            'retained-run',
        );
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->expects(self::once())->method('pipelineArtifactsExpiredBefore')
            ->with(self::isInstanceOf(\DateTimeImmutable::class), 1000)
            ->willReturn(new \ArrayIterator([$run]));
        $runs->expects(self::once())->method('flush');

        $storage = $this->createMock(EvidenceStorageInterface::class);
        $storage->expects(self::once())->method('deletePrefix')
            ->with('_pipeline/' . (string) $run->getId());

        $service = new WatchPipelineArtifactRetentionService($runs, new WatchPipelineArtifactStore($storage));
        self::assertSame(1, $service->purge(new \DateTimeImmutable('2026-07-22'), 1000));
        self::assertNotNull($run->getPipelineArtifactsDeletedAt());
    }

    public function testCronEventRegistersRetentionListener(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/src/Cron/Domain/Events/CronEvent.php');
        self::assertIsString($source);
        self::assertStringContainsString('Listener(PurgeExpiredWatchEvidence::class)', $source);
    }

    /** @param list<\Watch\Domain\Entities\WatchRunEntity> $runs */
    private function pipelineRetention(array $runs): WatchPipelineArtifactRetentionService
    {
        $repository = $this->createMock(WatchRunRepositoryInterface::class);
        $repository->method('pipelineArtifactsExpiredBefore')->willReturn(new \ArrayIterator($runs));
        return new WatchPipelineArtifactRetentionService(
            $repository,
            new WatchPipelineArtifactStore($this->createMock(EvidenceStorageInterface::class)),
        );
    }
}

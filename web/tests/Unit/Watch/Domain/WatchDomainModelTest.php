<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchDocumentEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;
use Watch\Domain\Services\EvidenceRetentionService;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchStatus;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchDomainModelTest extends TestCase
{
    public function testTechnicalFailureNeverDisablesWatch(): void
    {
        $watch = $this->watch();

        $watch->recordFailure('provider_timeout', 'Provider timed out.');
        self::assertSame(WatchStatus::ACTIVE, $watch->getStatus());
        self::assertSame(WatchHealth::DEGRADED, $watch->getHealth());

        $watch->recordFailure('provider_timeout', 'Provider timed out.');
        $watch->recordFailure('provider_timeout', 'Provider timed out.');
        self::assertSame(WatchStatus::ACTIVE, $watch->getStatus());
        self::assertSame(WatchHealth::ERROR, $watch->getHealth());
        self::assertNotNull($watch->getNextRunAt());

        $watch->recordSuccess();
        self::assertSame(WatchHealth::HEALTHY, $watch->getHealth());
        self::assertSame(0, $watch->getConsecutiveFailures());
    }

    /** 24/09 : deux échecs puis des exécutions partielles, qui livraient, affichaient « En erreur ». */
    public function testAPartialRunThatDeliveredBreaksTheFailureChain(): void
    {
        $watch = $this->watch();
        $watch->recordFailure('queued_stage_retry_exhausted', 'Interrompue.');
        $watch->recordFailure('queued_stage_retry_exhausted', 'Interrompue.');

        $watch->recordPartial();
        $watch->recordPartial();

        self::assertSame(WatchHealth::DEGRADED, $watch->getHealth());
        self::assertSame(0, $watch->getConsecutiveFailures());
        self::assertSame('partial_run', $watch->getLastErrorCode());
        self::assertNotNull($watch->getNextRunAt());
    }

    public function testTopicModeRequiresTopic(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);

        $this->expectException(InvalidArgumentException::class);
        new WatchEntity($workspace, $folder, $user, 'Marché', WatchMode::TOPIC);
    }

    public function testCriticalAlertThresholdsCannotBeLoweredBelowTheSafetyPolicy(): void
    {
        $watch = $this->watch();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('politique de sécurité des alertes critiques');
        $watch->configureThresholds(0.84, 0.70);
    }

    public function testCriticalAlertNoveltyCannotBeLoweredBelowTheSafetyPolicy(): void
    {
        $watch = $this->watch();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('politique de sécurité des alertes critiques');
        $watch->configureThresholds(0.85, 0.69);
    }

    public function testCriticalAlertThresholdsCanBeMadeStricter(): void
    {
        $watch = $this->watch()->configureThresholds(0.95, 0.90);

        self::assertSame(0.95, $watch->getMinConfidence());
        self::assertSame(0.90, $watch->getMinNovelty());
    }

    public function testSignalCannotExistWithoutEvidence(): void
    {
        $watch = $this->watch();
        $run = new WatchRunEntity($watch, 'run-no-evidence');

        $this->expectException(InvalidArgumentException::class);
        new WatchSignalEntity(
            $watch,
            $run,
            'A material change happened.',
            new WatchSignalAssessment(WatchSignalSeverity::CRITICAL, 0.95, 0.90, 2),
            new WatchSignalEvidence(hash('sha256', 'claim'), []),
        );
    }

    public function testDocumentRetainsAuditWhenRawEvidenceIsDeleted(): void
    {
        $watch = $this->watch();
        $run = new WatchRunEntity($watch, 'run-retention');
        $document = new WatchDocumentEntity(
            $watch,
            $run,
            null,
            'https://example.test/news',
            hash('sha256', 'content'),
            'tenant/watch/document.raw',
        );

        self::assertGreaterThan(new DateTimeImmutable('+89 days'), $document->getRawExpiresAt());
        self::assertSame('tenant/watch/document.raw', $document->forgetEvidence());
        self::assertNull($document->getEvidenceKey());
        self::assertNotNull($document->getEvidenceDeletedAt());
        self::assertSame(hash('sha256', 'content'), $document->getContentHash());
    }

    public function testRetentionDeletesBlobBeforeForgettingItsReference(): void
    {
        $watch = $this->watch();
        $run = new WatchRunEntity($watch, 'run-purge');
        $document = new WatchDocumentEntity(
            $watch,
            $run,
            null,
            'https://example.test/proof',
            hash('sha256', 'proof'),
            'proof.raw',
        );

        $documents = $this->createMock(WatchDocumentRepositoryInterface::class);
        $documents->method('evidenceExpiredBefore')->willReturn(new \ArrayIterator([$document]));
        $documents->method('purgeMetadataExpiredBefore')->willReturn(0);
        $documents->expects(self::once())->method('flush');

        $storage = $this->createMock(EvidenceStorageInterface::class);
        $storage->expects(self::once())->method('delete')->with('proof.raw');

        $result = (new EvidenceRetentionService($documents, $storage))->purge();
        self::assertSame(1, $result->evidenceDeleted);
        self::assertNull($document->getEvidenceKey());
    }

    public function testAlertUsesSignalSemanticKeyForSevenDayDeduplication(): void
    {
        $watch = $this->watch();
        $run = new WatchRunEntity($watch, 'run-alert');
        $signal = new WatchSignalEntity(
            $watch,
            $run,
            'Official supplier announced a critical recall.',
            new WatchSignalAssessment(
                WatchSignalSeverity::CRITICAL,
                0.95,
                0.90,
                1,
                WatchSourceAuthority::PRIMARY,
            ),
            new WatchSignalEvidence(hash('sha256', 'recall-v1'), ['document-id']),
            WatchSignalDisposition::IMMEDIATE,
        );
        $alert = new WatchAlertEntity($watch, $signal);

        self::assertSame($signal->getSemanticKey(), $alert->getSemanticKey());
        self::assertGreaterThan(new DateTimeImmutable('+6 days'), $alert->getDedupUntil());
    }

    private function watch(): WatchEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        return new WatchEntity($workspace, $folder, $user, 'Marché', WatchMode::URL);
    }
}

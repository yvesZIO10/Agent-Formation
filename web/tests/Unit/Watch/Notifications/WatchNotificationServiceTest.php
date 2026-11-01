<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Notifications;

use ArrayIterator;
use DateTimeImmutable;
use DateTimeInterface;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use RuntimeException;
use Shared\Infrastructure\Email\EmailService;
use Tests\Support\Fixtures;
use Watch\Application\Intelligence\WatchDigestSynthesizer;
use Watch\Application\Services\WatchDigestScheduler;
use Watch\Application\Services\WatchAlertManager;
use Watch\Application\Services\WatchNotificationService;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Notifications\WatchNotificationGatewayInterface;
use Watch\Domain\Notifications\WatchNotificationReceipt;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchDeliveryStatus;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Infrastructure\Notifications\DefaultWatchNotificationGateway;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchNotificationServiceTest extends TestCase
{
    public function testAlertIsDeliveredOncePerChannelAndFailedEmailResumes(): void
    {
        $watch = $this->watch();
        $alert = new WatchAlertEntity($watch, $this->signal(WatchSignalDisposition::IMMEDIATE, $watch));
        $alerts = $this->createMock(WatchAlertRepositoryInterface::class);
        $digests = $this->createMock(WatchDigestRepositoryInterface::class);
        $gateway = new RecordingWatchNotificationGateway(failFirstEmail: true);
        $service = new WatchNotificationService($alerts, $digests, $gateway);

        $first = $service->deliverAlert($alert);
        self::assertSame(['delivered' => 1, 'failed' => 1, 'skipped' => 0], $first);
        self::assertSame(WatchDeliveryStatus::FAILED, $alert->getStatus());
        self::assertTrue($alert->isDeliveredTo('internal'));
        self::assertFalse($alert->isDeliveredTo('email'));
        self::assertSame(1, $alert->getDeliveryState()['email']['attempts']);

        $alert->acknowledge();
        $second = $service->deliverAlert($alert);
        self::assertSame(['delivered' => 1, 'failed' => 0, 'skipped' => 1], $second);
        self::assertSame(WatchDeliveryStatus::ACKNOWLEDGED, $alert->getStatus());
        self::assertSame(1, $gateway->alertInternalCalls);
        self::assertSame(2, $gateway->alertEmailCalls);

        self::assertSame(['delivered' => 0, 'failed' => 0, 'skipped' => 2], $service->deliverAlert($alert));
        self::assertSame(1, $gateway->alertInternalCalls);
        self::assertSame(2, $gateway->alertEmailCalls);
    }

    public function testDigestIsReproducibleAndDeliveredOncePerChannel(): void
    {
        $watch = $this->watch();
        $start = new DateTimeImmutable('2026-07-21T08:00:00Z');
        $end = new DateTimeImmutable('2026-07-22T08:00:00Z');
        $digest = (new WatchDigestEntity($watch, $start, $end, $end, 'UTC'))->render('Synthese stable', ['signal-1']);
        $same = (new WatchDigestEntity($watch, $start, $end, $end, 'UTC'))->render('Synthese stable', ['signal-1']);
        self::assertSame($digest->getChecksum(), $same->getChecksum());

        $gateway = new RecordingWatchNotificationGateway();
        $service = new WatchNotificationService(
            $this->createMock(WatchAlertRepositoryInterface::class),
            $this->createMock(WatchDigestRepositoryInterface::class),
            $gateway,
        );
        self::assertSame(['delivered' => 2, 'failed' => 0, 'skipped' => 0], $service->deliverDigest($digest));
        self::assertSame(WatchDeliveryStatus::DELIVERED, $digest->getStatus());
        self::assertSame(['delivered' => 0, 'failed' => 0, 'skipped' => 2], $service->deliverDigest($digest));
        self::assertSame(1, $gateway->digestInternalCalls);
        self::assertSame(1, $gateway->digestEmailCalls);
    }

    public function testDigestScheduleKeepsEightOclockAcrossDaylightSavingTime(): void
    {
        $watch = $this->watch('Europe/Paris');
        $watch->configureNotifications(true, true, '08:00');
        $watch->scheduleNextDigest(new DateTimeImmutable('2026-03-28T22:00:00Z'));

        self::assertSame('2026-03-29T06:00:00+00:00', $watch->getNextDigestAt()?->format(DATE_ATOM));
        $watch->pause();
        self::assertNull($watch->getNextDigestAt());
        $watch->activate();
        self::assertNotNull($watch->getNextDigestAt());
    }

    public function testDueDigestContainsOnlyRepositorySelectedSignalsAndIsDelivered(): void
    {
        $watch = $this->watch();
        $watch->scheduleNextDigest(new DateTimeImmutable('2026-07-21T08:00:00Z'));
        $signal = $this->signal(WatchSignalDisposition::DIGEST, $watch);
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('dueDigests')->willReturn(new ArrayIterator([$watch]));
        $signals = $this->createMock(WatchSignalRepositoryInterface::class);
        $signals->method('forDigest')->willReturn(new ArrayIterator([$signal]));
        $digests = $this->createMock(WatchDigestRepositoryInterface::class);
        $digests->method('findWindow')->willReturn(null);
        $created = null;
        $digests->method('add')->willReturnCallback(
            function (WatchDigestEntity $digest) use (&$created, $digests): WatchDigestRepositoryInterface {
                $created = $digest;
                return $digests;
            }
        );
        $gateway = new RecordingWatchNotificationGateway();
        $notifications = new WatchNotificationService(
            $this->createMock(WatchAlertRepositoryInterface::class),
            $digests,
            $gateway,
        );
        $scheduler = new WatchDigestScheduler(
            $watches,
            $signals,
            $digests,
            new WatchDigestSynthesizer(),
            $notifications,
        );

        $report = $scheduler->processDue(new DateTimeImmutable('2026-07-22T08:01:00Z'));

        self::assertSame(['created' => 1, 'delivered' => 2, 'empty' => 0], $report);
        self::assertInstanceOf(WatchDigestEntity::class, $created);
        self::assertStringContainsString($signal->getClaim(), $created->getSummary() ?? '');
        self::assertSame([(string) $signal->getId()], $created->getSignalIds());
        self::assertSame('2026-07-23T08:00:00+00:00', $watch->getNextDigestAt()?->format(DATE_ATOM));
    }

    public function testEmailGatewayUsesCanonicalLinksAndDeterministicMessageIds(): void
    {
        $watch = $this->watch();
        $alert = new WatchAlertEntity($watch, $this->signal(WatchSignalDisposition::IMMEDIATE, $watch));
        $start = new DateTimeImmutable('2026-07-21T08:00:00Z');
        $end = new DateTimeImmutable('2026-07-22T08:00:00Z');
        $digest = (new WatchDigestEntity($watch, $start, $end, $end, 'UTC'))->render('Synthese', ['signal-1']);
        $messages = [];
        $email = $this->createMock(EmailService::class);
        $email->expects(self::exactly(2))->method('sendTemplateOrFail')
            ->willReturnCallback(function (...$arguments) use (&$messages): void {
                $messages[] = $arguments;
            });
        $gateway = new DefaultWatchNotificationGateway($email, new CanonicalPublicUrl('app.example.test', true));

        $gateway->deliverAlert($alert, 'email', 'alert-key');
        $gateway->deliverDigest($digest, 'email', 'digest-key');

        self::assertSame('@emails/watch-alert.twig', $messages[0][1]);
        self::assertStringStartsWith('https://app.example.test/app/routines?watch_id=', $messages[0][2]['watch_url']);
        self::assertSame('alert-key@watch.avatawork.local', $messages[0][4]);
        self::assertSame('@emails/watch-digest.twig', $messages[1][1]);
        self::assertSame('digest-key@watch.avatawork.local', $messages[1][4]);
        self::assertFileExists(dirname(__DIR__, 4) . '/resources/emails/watch-alert.twig');
        self::assertFileExists(dirname(__DIR__, 4) . '/resources/emails/watch-digest.twig');
    }

    public function testRunGroupsCriticalSignalsIntoASingleEmailWhileKeepingInAppAlertsPerSignal(): void
    {
        $watch = $this->watch();
        $run = new WatchRunEntity($watch, 'batch-' . bin2hex(random_bytes(4)));
        $batch = [];
        foreach (['Premier signal critique.', 'Deuxieme signal critique.', 'Troisieme signal critique.'] as $claim) {
            $batch[] = new WatchAlertEntity($watch, $this->signalForRun($run, $watch, $claim));
        }

        $alerts = new RunScopedAlertRepository($batch);
        $gateway = new RecordingWatchNotificationGateway();
        $service = new WatchNotificationService(
            $alerts,
            $this->createMock(WatchDigestRepositoryInterface::class),
            $gateway,
        );

        $report = $service->deliverRunAlerts($run);

        // Three in-app alerts, one single e-mail covering the three signals.
        self::assertSame(3, $gateway->alertInternalCalls);
        self::assertSame(1, $gateway->alertEmailCalls);
        self::assertSame([3], $gateway->alertEmailBatchSizes);
        self::assertSame(['delivered' => 6, 'failed' => 0, 'skipped' => 0], $report);

        foreach ($batch as $alert) {
            self::assertTrue($alert->isDeliveredTo('internal'));
            self::assertTrue($alert->isDeliveredTo('email'));
            self::assertSame(3, $alert->getDeliveryState()['email']['batch_size']);
        }
        // Every alert of the run shares the batch idempotency key.
        self::assertCount(
            1,
            array_unique(array_map(
                static fn(WatchAlertEntity $alert): string
                    => (string) $alert->getDeliveryState()['email']['idempotency_key'],
                $batch,
            )),
        );

        // Replaying the run must not send a second e-mail.
        $replay = $service->deliverRunAlerts($run);
        self::assertSame(1, $gateway->alertEmailCalls);
        self::assertSame(['delivered' => 0, 'failed' => 0, 'skipped' => 6], $replay);
    }

    public function testAlertManagerCreatesOnlyOneAlertForAReviewedSignal(): void
    {
        $watch = $this->watch();
        $signal = $this->signal(WatchSignalDisposition::IMMEDIATE, $watch);
        $alerts = $this->createMock(WatchAlertRepositoryInterface::class);
        $persisted = null;
        $alerts->expects(self::exactly(2))->method('findBySignal')
            ->willReturnCallback(static function () use (&$persisted): ?WatchAlertEntity {
                return $persisted;
            });
        $alerts->expects(self::once())->method('findActiveSemantic')->willReturn(null);
        $alerts->expects(self::once())->method('add')
            ->willReturnCallback(
                function (WatchAlertEntity $alert) use (&$persisted, $alerts): WatchAlertRepositoryInterface {
                    $persisted = $alert;
                    return $alerts;
                }
            );
        $manager = new WatchAlertManager($alerts);

        self::assertInstanceOf(WatchAlertEntity::class, $manager->createForSignal($signal));
        self::assertNull($manager->createForSignal($signal));
    }

    private function signalForRun(WatchRunEntity $run, WatchEntity $watch, string $claim): WatchSignalEntity
    {
        return new WatchSignalEntity(
            $watch,
            $run,
            $claim,
            new WatchSignalAssessment(WatchSignalSeverity::CRITICAL, 0.95, 0.90, 2),
            new WatchSignalEvidence(hash('sha256', $claim), ['proof/document']),
            WatchSignalDisposition::IMMEDIATE,
        );
    }

    private function watch(string $timezone = 'UTC'): WatchEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        return new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Marche',
            WatchMode::URL,
            new WatchConfiguration(timezone: $timezone),
        );
    }

    private function signal(WatchSignalDisposition $disposition, ?WatchEntity $watch = null): WatchSignalEntity
    {
        $watch ??= $this->watch();
        $run = new WatchRunEntity($watch, 'notification-' . bin2hex(random_bytes(4)));
        return new WatchSignalEntity(
            $watch,
            $run,
            'Un changement exploitable a ete confirme.',
            new WatchSignalAssessment(
                $disposition === WatchSignalDisposition::IMMEDIATE
                    ? WatchSignalSeverity::CRITICAL
                    : WatchSignalSeverity::HIGH,
                0.95,
                0.90,
                2,
            ),
            new WatchSignalEvidence(hash('sha256', (string) $run->getId()), ['proof/document']),
            $disposition,
        );
    }
}

/** Minimal alert repository returning a fixed run scope, iterable like the real one. */
final class RunScopedAlertRepository implements WatchAlertRepositoryInterface
{
    /** @param list<WatchAlertEntity> $alerts */
    public function __construct(private array $alerts)
    {
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->alerts);
    }
    public function slice(int $start, int $size = 20): self
    {
        return $this;
    }
    public function count(): int
    {
        return count($this->alerts);
    }
    public function setMaxResults(?MaxResults $maxResults): static
    {
        return $this;
    }
    public function filterByRun(WatchRunEntity $run): static
    {
        return $this;
    }
    public function filterByWatch(WatchEntity $watch): static
    {
        return $this;
    }
    public function add(WatchAlertEntity $alert): static
    {
        return $this;
    }
    public function find(Id $id): ?WatchAlertEntity
    {
        return null;
    }
    public function findBySignal(WatchSignalEntity $signal): ?WatchAlertEntity
    {
        return null;
    }
    public function findActiveSemantic(
        WatchEntity $watch,
        string $semanticKey,
        DateTimeInterface $at,
    ): ?WatchAlertEntity {
        return null;
    }
    public function pendingDelivery(int $limit = 100): Iterator
    {
        yield from [];
    }
    public function flush(): void
    {
    }
}

final class RecordingWatchNotificationGateway implements WatchNotificationGatewayInterface
{
    public int $alertInternalCalls = 0;
    public int $alertEmailCalls = 0;
    public int $digestInternalCalls = 0;
    public int $digestEmailCalls = 0;

    /** @var list<int> size of every batched alert e-mail, in order */
    public array $alertEmailBatchSizes = [];

    public function __construct(private bool $failFirstEmail = false)
    {
    }

    /** @param non-empty-list<WatchAlertEntity> $alerts */
    public function deliverAlertBatch(array $alerts, string $idempotencyKey): WatchNotificationReceipt
    {
        ++$this->alertEmailCalls;
        $this->alertEmailBatchSizes[] = count($alerts);
        if ($this->failFirstEmail) {
            $this->failFirstEmail = false;
            throw new RuntimeException('SMTP unavailable');
        }

        return new WatchNotificationReceipt('email:batch:' . $idempotencyKey);
    }

    public function deliverAlert(
        WatchAlertEntity $alert,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt {
        if ($channel === 'internal') {
            ++$this->alertInternalCalls;
        } else {
            ++$this->alertEmailCalls;
            if ($this->failFirstEmail) {
                $this->failFirstEmail = false;
                throw new RuntimeException('SMTP unavailable');
            }
        }
        return new WatchNotificationReceipt($channel . ':' . $idempotencyKey);
    }

    public function deliverDigest(
        WatchDigestEntity $digest,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt {
        if ($channel === 'internal') {
            ++$this->digestInternalCalls;
        } else {
            ++$this->digestEmailCalls;
        }
        return new WatchNotificationReceipt($channel . ':' . $idempotencyKey);
    }
}

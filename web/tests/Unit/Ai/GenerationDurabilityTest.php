<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\GenerationRunService;
use Ai\Domain\Exceptions\GenerationInProgressException;
use Ai\Domain\Exceptions\WorkspaceGenerationLimitException;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\ReleaseExpiredCreditReservations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class GenerationDurabilityTest extends TestCase
{
    public function testOnlyOneRunCanBeActiveAndCompletedRetryIsReplayed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Persisted');
        $connection = $this->connection();
        $this->createRunTable($connection);
        $service = new GenerationRunService($this->entityManager($connection));

        $run = $service->start($conversation, $workspace, $user, $this->uuid());

        $this->expectException(GenerationInProgressException::class);
        try {
            $service->start($conversation, $workspace, $user, $this->uuid());
        } finally {
            $service->complete($run->id, $message);
            $replayed = $service->start(
                $conversation,
                $workspace,
                $user,
                $this->lastIdempotencyKey($connection)
            );
            self::assertTrue($replayed->isCompleted());
            self::assertSame((string) $message->getId(), $replayed->messageId);
        }
    }

    public function testCreditReservationSettlesExactlyOnce(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $em = $this->entityManager($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::once())->method('consume');
        $service = new CreditReservationService($em, $billing);
        $model = new Model('test-model');

        $id = $service->reserve(
            $workspace,
            new CreditCount(5),
            $model,
            'chat',
            $this->uuid()
        );
        self::assertNotNull($id);

        $service->settle($id, $workspace, new CreditCount(3), $model);
        $service->settle($id, $workspace, new CreditCount(3), $model);

        self::assertSame(
            'settled',
            $connection->fetchOne('SELECT status FROM credit_reservation')
        );
        self::assertSame(
            3.0,
            (float) $connection->fetchOne('SELECT actual_credit_count FROM credit_reservation')
        );
    }

    public function testReservationCannotBeSettledAgainstAnotherWorkspace(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $em = $this->entityManager($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::never())->method('consume');
        $service = new CreditReservationService($em, $billing);
        $model = new Model('test-model');

        $id = $service->reserve(
            $workspace,
            new CreditCount(5),
            $model,
            'chat',
            $this->uuid()
        );
        self::assertNotNull($id);

        $service->settle($id, $otherWorkspace, new CreditCount(3), $model);
        self::assertSame(
            'reserved',
            $connection->fetchOne('SELECT status FROM credit_reservation')
        );

        $service->release($id, $workspace);
        self::assertSame(
            'released',
            $connection->fetchOne('SELECT status FROM credit_reservation')
        );
    }

    public function testReservationHandleReplaysWithoutAllocatingTwice(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $em = $this->entityManager($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $service = new CreditReservationService($em, $billing);
        $model = new Model('test-model');
        $correlation = $this->uuid();

        $created = $service->reserveHandle(
            $workspace,
            new CreditCount(5),
            $model,
            'web_preview',
            $correlation,
        );
        $replayed = $service->reserveHandle(
            $workspace,
            new CreditCount(5),
            $model,
            'web_preview',
            $correlation,
        );

        self::assertNotNull($created);
        self::assertNotNull($replayed);
        self::assertTrue($created->created);
        self::assertTrue($replayed->isReplay());
        self::assertSame(
            $created->reservationId,
            $replayed->reservationId,
        );
        self::assertSame(
            1,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM credit_reservation')
        );
    }

    public function testReleasedReservationIsReallocatedBeforeRetry(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::exactly(2))->method('reserve');
        $billing->expects(self::once())->method('release');
        $service = new CreditReservationService(
            $this->entityManager($connection),
            $billing,
        );
        $model = new Model('test-model');
        $correlation = $this->uuid();

        $first = $service->reserveHandle(
            $workspace,
            new CreditCount(5),
            $model,
            'web_preview',
            $correlation,
        );
        self::assertNotNull($first);
        $service->release($first, $workspace);

        $retry = $service->reserveHandle(
            $workspace,
            new CreditCount(5),
            $model,
            'web_preview',
            $correlation,
        );

        self::assertNotNull($retry);
        self::assertTrue($retry->isReserved());
        self::assertFalse($retry->isReplay());
        self::assertSame(
            $first->reservationId,
            $retry->reservationId,
        );
        self::assertSame(
            'reserved',
            $connection->fetchOne(
                'SELECT status FROM credit_reservation',
            ),
        );
    }

    public function testProviderReservationCanBeClaimedOnlyOnce(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $service = new CreditReservationService(
            $this->entityManager($connection),
            $billing,
        );
        $fingerprint = hash('sha256', 'same-payload');
        $handle = $service->reserveHandle(
            $workspace,
            new CreditCount(5),
            new Model('test-model'),
            'web_preview',
            $this->uuid(),
            requestFingerprint: $fingerprint,
        );
        self::assertNotNull($handle);

        self::assertTrue($service->claimProviderCall($handle, $workspace));
        self::assertFalse($service->claimProviderCall($handle, $workspace));
        self::assertSame(
            'executing',
            $connection->fetchOne(
                'SELECT status FROM credit_reservation',
            ),
        );
    }

    public function testIdempotencyFingerprintMismatchIsRejected(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $service = new CreditReservationService(
            $this->entityManager($connection),
            $billing,
        );
        $correlation = $this->uuid();
        $service->reserveHandle(
            $workspace,
            new CreditCount(5),
            new Model('test-model'),
            'web_preview',
            $correlation,
            requestFingerprint: hash('sha256', 'first-payload'),
        );

        $this->expectException(\InvalidArgumentException::class);
        $service->reserveHandle(
            $workspace,
            new CreditCount(5),
            new Model('test-model'),
            'web_preview',
            $correlation,
            requestFingerprint: hash('sha256', 'different-payload'),
        );
    }

    public function testExpiredExecutingReservationSettlesEstimate(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::once())->method('consume')->with(
            $workspace,
            self::callback(
                static fn(CreditCount $cost): bool =>
                    (float) $cost->value === 9.0,
            ),
            self::isInstanceOf(Model::class),
        );
        $service = new CreditReservationService(
            $this->entityManager($connection),
            $billing,
        );
        $handle = $service->reserveHandle(
            $workspace,
            new CreditCount(9),
            new Model('test-model'),
            'web_scrape',
            $this->uuid(),
        );
        self::assertNotNull($handle);
        self::assertTrue(
            $service->claimProviderCall($handle, $workspace),
        );

        $service->expire($handle, $workspace);

        self::assertSame(
            'settled',
            $connection->fetchOne(
                'SELECT status FROM credit_reservation',
            ),
        );
    }

    public function testExpiryCanSettleTheConservativeEstimate(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $em = $this->entityManager($connection);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::once())->method('consume')->with(
            $workspace,
            self::callback(
                static fn(CreditCount $cost): bool => (float) $cost->value === 7.0
            ),
            self::callback(
                static fn(Model $model): bool => $model->value === 'test-model'
            ),
        );
        $service = new CreditReservationService($em, $billing);

        $handle = $service->reserveHandle(
            $workspace,
            new CreditCount(7),
            new Model('test-model'),
            'web_crawl',
            $this->uuid(),
            CreditReservationService::EXPIRY_SETTLE_ESTIMATE,
        );
        self::assertNotNull($handle);

        $service->expire($handle, $workspace);

        self::assertSame(
            'settled',
            $connection->fetchOne('SELECT status FROM credit_reservation')
        );
        self::assertSame(
            7.0,
            (float) $connection->fetchOne(
                'SELECT actual_credit_count FROM credit_reservation'
            )
        );
    }

    public function testIdempotencyKeyIsScopedToConversation(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $firstConversation = Fixtures::conversation($workspace, $user);
        $secondConversation = Fixtures::conversation($workspace, $user);
        $connection = $this->connection();
        $this->createRunTable($connection);
        $service = new GenerationRunService($this->entityManager($connection));
        $key = $this->uuid();

        $first = $service->start($firstConversation, $workspace, $user, $key);
        $second = $service->start($secondConversation, $workspace, $user, $key);

        self::assertNotSame(
            $first->id,
            $second->id,
        );
        self::assertSame(2, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM conversation_generation_run'
        ));
    }

    public function testTenSubmissionsOnOneConversationLeaveOneActiveRun(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $connection = $this->connection();
        $this->createRunTable($connection);
        $service = new GenerationRunService($this->entityManager($connection));
        $accepted = 0;
        $conflicts = 0;

        for ($i = 0; $i < 10; $i++) {
            try {
                $service->start(
                    $conversation,
                    $workspace,
                    $user,
                    $this->uuid()
                );
                $accepted++;
            } catch (GenerationInProgressException) {
                $conflicts++;
            }
        }

        self::assertSame(1, $accepted);
        self::assertSame(9, $conflicts);
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM conversation_generation_run WHERE status = 'running'"
        ));
    }

    public function testTenConversationsCanHaveIndependentActiveRuns(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createRunTable($connection);
        $service = new GenerationRunService($this->entityManager($connection));

        for ($i = 0; $i < 10; $i++) {
            $service->start(
                Fixtures::conversation($workspace, $user),
                $workspace,
                $user,
                $this->uuid()
            );
        }

        self::assertSame(10, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM conversation_generation_run WHERE status = 'running'"
        ));
    }

    public function testFailedAndCancelledRunsAreTerminalOnRetry(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $connection = $this->connection();
        $this->createRunTable($connection);
        $service = new GenerationRunService($this->entityManager($connection));

        $failedKey = $this->uuid();
        $failed = $service->start($conversation, $workspace, $user, $failedKey);
        $partial = Fixtures::userMessage($conversation, $user, 'Partial');
        $service->fail($failed->id, (string) $partial->getId());
        $failedReplay = $service->start(
            $conversation,
            $workspace,
            $user,
            $failedKey
        );
        self::assertSame('failed', $failedReplay->status);
        self::assertSame((string) $partial->getId(), $failedReplay->messageId);

        $cancelledKey = $this->uuid();
        $cancelled = $service->start($conversation, $workspace, $user, $cancelledKey);
        $service->cancel($cancelled->id);
        self::assertSame(
            'cancelled',
            $service->start($conversation, $workspace, $user, $cancelledKey)->status
        );
    }

    public function testCronFailsStaleRunAndReleasesItsReservation(): void
    {
        $connection = $this->connection();
        $this->createRunTable($connection);
        $this->createReservationTable($connection);
        $connection->executeStatement(
            'CREATE TABLE workspace ('
                . 'id BLOB PRIMARY KEY, allocated_credit_count NUMERIC(23,11) NULL)'
        );

        $workspaceId = \Ramsey\Uuid\Uuid::uuid7();
        $runId = \Ramsey\Uuid\Uuid::uuid7();
        $reservationId = \Ramsey\Uuid\Uuid::uuid7();
        $old = (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s');
        $future = (new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s');
        $connection->insert('workspace', [
            'id' => $workspaceId->getBytes(),
            'allocated_credit_count' => 5,
        ], ['id' => \Doctrine\DBAL\ParameterType::BINARY]);
        $connection->insert('conversation_generation_run', [
            'id' => $runId->getBytes(),
            'conversation_id' => \Ramsey\Uuid\Uuid::uuid7()->getBytes(),
            'active_conversation_id' => \Ramsey\Uuid\Uuid::uuid7()->getBytes(),
            'workspace_id' => $workspaceId->getBytes(),
            'user_id' => \Ramsey\Uuid\Uuid::uuid7()->getBytes(),
            'idempotency_key' => $this->uuid(),
            'status' => 'running',
            'started_at' => $old,
            'heartbeat_at' => $old,
            'expires_at' => $future,
        ], [
            'id' => \Doctrine\DBAL\ParameterType::BINARY,
            'conversation_id' => \Doctrine\DBAL\ParameterType::BINARY,
            'active_conversation_id' => \Doctrine\DBAL\ParameterType::BINARY,
            'workspace_id' => \Doctrine\DBAL\ParameterType::BINARY,
            'user_id' => \Doctrine\DBAL\ParameterType::BINARY,
        ]);
        $connection->insert('credit_reservation', [
            'id' => $reservationId->getBytes(),
            'workspace_id' => $workspaceId->getBytes(),
            'correlation_id' => $runId->toString(),
            'operation' => 'chat',
            'model' => 'test-model',
            'estimated_credit_count' => 4,
            'status' => 'reserved',
            'request_fingerprint' => str_repeat('0', 64),
            'created_at' => $old,
            'expires_at' => $future,
        ], [
            'id' => \Doctrine\DBAL\ParameterType::BINARY,
            'workspace_id' => \Doctrine\DBAL\ParameterType::BINARY,
        ]);

        $staleIds = $connection->fetchFirstColumn(
            "SELECT id FROM conversation_generation_run WHERE status = 'running'"
                . ' AND (heartbeat_at < ? OR started_at < ?)',
            [
                (new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s'),
                (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'),
            ]
        );
        self::assertCount(1, $staleIds);
        self::assertSame(
            $runId->toString(),
            \Ramsey\Uuid\Uuid::fromBytes((string) $staleIds[0])->toString()
        );

        $listener = new ReleaseExpiredCreditReservations(
            $this->entityManager($connection)
        );
        $listener(new CronEvent());

        self::assertSame(
            'failed',
            $connection->fetchOne('SELECT status FROM conversation_generation_run')
        );
        self::assertSame(
            'released',
            $connection->fetchOne('SELECT status FROM credit_reservation')
        );
        self::assertSame(
            1.0,
            (float) $connection->fetchOne('SELECT allocated_credit_count FROM workspace')
        );
    }

    public function testCronScrubsExpiredTerminalProviderResults(): void
    {
        $connection = $this->connection();
        $this->createReservationTable($connection);
        $workspaceId = \Ramsey\Uuid\Uuid::uuid7();
        $connection->insert('credit_reservation', [
            'id' => \Ramsey\Uuid\Uuid::uuid7()->getBytes(),
            'workspace_id' => $workspaceId->getBytes(),
            'correlation_id' => 'expired-provider-result',
            'operation' => 'web_preview',
            'model' => 'web_research',
            'estimated_credit_count' => 0,
            'actual_credit_count' => 0,
            'status' => 'settled',
            'expiry_policy' => 'release',
            'request_fingerprint' => str_repeat('a', 64),
            'provider_result' => '{"preview":{"links":[]}}',
            'created_at' => (new \DateTimeImmutable('-2 hours'))
                ->format('Y-m-d H:i:s'),
            'expires_at' => (new \DateTimeImmutable('-1 hour'))
                ->format('Y-m-d H:i:s'),
            'settled_at' => (new \DateTimeImmutable('-90 minutes'))
                ->format('Y-m-d H:i:s'),
        ], [
            'id' => \Doctrine\DBAL\ParameterType::BINARY,
            'workspace_id' => \Doctrine\DBAL\ParameterType::BINARY,
        ]);

        (new ReleaseExpiredCreditReservations(
            $this->entityManager($connection),
        ))(new CronEvent());

        self::assertNull($connection->fetchOne(
            'SELECT provider_result FROM credit_reservation',
        ));
    }

    public function testAWorkspaceCannotHoldMoreConcurrentRunsThanTheCap(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $connection = $this->connection();
        $this->createRunTable($connection);
        $service = new GenerationRunService($this->entityManager($connection));

        // One run per conversation is allowed; the cap is on the workspace.
        for ($i = 0; $i < GenerationRunService::MAX_RUNNING_PER_WORKSPACE; $i++) {
            $service->start(Fixtures::conversation($workspace, $user), $workspace, $user, $this->uuid());
        }

        try {
            $service->start(Fixtures::conversation($workspace, $user), $workspace, $user, $this->uuid());
            self::fail('The workspace cap must refuse one more concurrent generation.');
        } catch (WorkspaceGenerationLimitException $error) {
            self::assertStringContainsString(
                (string) GenerationRunService::MAX_RUNNING_PER_WORKSPACE,
                $error->getMessage()
            );
        }
    }

    private function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private function entityManager(Connection $connection): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        return $em;
    }

    private function createRunTable(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE conversation_generation_run (
 id BLOB PRIMARY KEY, conversation_id BLOB NOT NULL,
 active_conversation_id BLOB NULL UNIQUE, workspace_id BLOB NOT NULL,
 user_id BLOB NOT NULL, message_id BLOB NULL, idempotency_key VARCHAR(64) NOT NULL,
 status VARCHAR(16) NOT NULL, started_at DATETIME NOT NULL,
 heartbeat_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, finished_at DATETIME NULL,
 UNIQUE (workspace_id, conversation_id, idempotency_key)
)
SQL);
    }

    private function createReservationTable(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE credit_reservation (
 id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL, correlation_id VARCHAR(64) NOT NULL,
 operation VARCHAR(128) NOT NULL, model VARCHAR(255) NOT NULL,
 estimated_credit_count NUMERIC(23,11) NOT NULL,
 actual_credit_count NUMERIC(23,11) NULL, status VARCHAR(16) NOT NULL,
 expiry_policy VARCHAR(32) NOT NULL DEFAULT 'release',
 request_fingerprint VARCHAR(64) NOT NULL, provider_result TEXT NULL,
 created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, settled_at DATETIME NULL
 ,UNIQUE (workspace_id, correlation_id, operation)
)
SQL);
    }

    private function uuid(): string
    {
        return \Ramsey\Uuid\Uuid::uuid7()->toString();
    }

    private function lastIdempotencyKey(Connection $connection): string
    {
        return (string) $connection->fetchOne(
            'SELECT idempotency_key FROM conversation_generation_run ORDER BY started_at LIMIT 1'
        );
    }
}

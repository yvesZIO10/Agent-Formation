<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\ReleaseExpiredCreditReservations;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use File\Infrastructure\PrivateStorageMigrationService;
use Presentation\RequestHandlers\Api\WorkFolders\ListWorkFoldersRequestHandler;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorageInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\Presence\UserPresenceRecorder;
use User\Infrastructure\SSO\Exceptions\InvalidOAuthTransactionException;
use User\Infrastructure\SSO\OAuthTransactionStore;

/**
 * US-058: the services that talk to the database in plain SQL were only
 * exercised on SQLite. They run here against the real MySQL schema.
 */
final class RawSqlServicesTest extends MySqlTestCase
{
    public function testRateLimiterCountsAttemptsAtomically(): void
    {
        $limiter = new PersistentRateLimiter($this->entityManager(), 'integration-hmac-key');
        $now = new DateTimeImmutable('@1700000000');

        self::assertTrue($limiter->consume('recovery', 'person@example.test', 2, 60, $now)->allowed);
        self::assertTrue($limiter->consume('recovery', 'person@example.test', 2, 60, $now)->allowed);
        $blocked = $limiter->consume('recovery', 'person@example.test', 2, 60, $now);

        self::assertFalse($blocked->allowed);
        self::assertSame(3, $blocked->attempts);

        $stored = $this->connection()->fetchAllAssociative('SELECT key_hash, attempts FROM security_rate_limit');
        self::assertCount(1, $stored);
        self::assertSame(3, (int) $stored[0]['attempts']);
        self::assertStringNotContainsString('person@example.test', (string) $stored[0]['key_hash']);

        self::assertSame(1, $limiter->prune($now->modify('+2 minutes')));
    }

    public function testOAuthTransactionIsConsumedExactlyOnce(): void
    {
        $store = new OAuthTransactionStore($this->entityManager());
        $started = $store->begin('google', true);

        $consumed = $store->consume($started->state, 'google', $started->browserBinding);
        self::assertSame($started->codeVerifier, $consumed->codeVerifier);
        self::assertSame($started->nonce, $consumed->nonce);

        $this->expectException(InvalidOAuthTransactionException::class);
        $store->consume($started->state, 'google', $started->browserBinding);
    }

    public function testAuditTrailIsChainedAndVerifiable(): void
    {
        $audit = new SecurityAuditTrail(
            $this->connection(),
            str_repeat('a', 40),
            [1 => str_repeat('audit-fixture-key-', 2)],
            1,
        );

        $audit->record('auth.login', 'success', 'user', 'user-raw-id', 'session', 'session-raw-id');
        $audit->record('billing.payment', 'verified', 'user', 'user-raw-id', 'order', 'order-raw-id');

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT previous_hash, entry_hash, actor_ref FROM security_audit_log ORDER BY sequence_id',
        );
        self::assertCount(2, $rows);
        self::assertSame($rows[0]['entry_hash'], $rows[1]['previous_hash']);
        self::assertStringNotContainsString('user-raw-id', (string) $rows[0]['actor_ref']);
        self::assertSame(2, $audit->verify());
    }

    public function testExpiredCreditReservationIsReleasedWithoutNegativeBalance(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        $connection = $this->connection();
        $workspaceId = $workspace->getId()->getValue()->getBytes();
        $reservationId = Uuid::uuid4()->getBytes();
        $connection->executeStatement(
            'UPDATE workspace SET allocated_credit_count = 20 WHERE id = ?',
            [$workspaceId],
            [ParameterType::BINARY],
        );
        $connection->insert('credit_reservation', [
            'id' => $reservationId,
            'workspace_id' => $workspaceId,
            'correlation_id' => Uuid::uuid4()->toString(),
            'operation' => 'integration-test',
            'model' => 'test-model',
            'estimated_credit_count' => '50',
            'status' => 'reserved',
            'created_at' => '2026-01-01 00:00:00',
            'expires_at' => '2026-01-01 00:10:00',
        ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);

        (new ReleaseExpiredCreditReservations($this->entityManager()))(new CronEvent());

        self::assertSame('released', $connection->fetchOne(
            'SELECT status FROM credit_reservation WHERE id = ?',
            [$reservationId],
            [ParameterType::BINARY],
        ));
        self::assertSame(0.0, (float) $connection->fetchOne(
            'SELECT allocated_credit_count FROM workspace WHERE id = ?',
            [$workspaceId],
            [ParameterType::BINARY],
        ));
    }

    /** @dataProvider activityTables */
    public function testFolderActivityStatementRuns(string $table): void
    {
        $rows = $this->connection()->executeQuery(
            ListWorkFoldersRequestHandler::lastActivitySql($table),
            ['ids' => [Uuid::uuid4()->getBytes(), Uuid::uuid4()->getBytes()]],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();

        self::assertSame([], $rows);
    }

    public function testUploadMigrationQueryAcceptsItsBoundLimit(): void
    {
        $service = new PrivateStorageMigrationService(
            $this->createStub(CdnInterface::class),
            $this->createStub(PrivateStorageInterface::class),
            $this->createStub(PrivateEmbeddingStorageInterface::class),
        );

        $result = $service->migrateUploads($this->connection(), 5, true);

        self::assertSame(0, $result['migrated']);
        self::assertSame(0, $result['failed']);
        self::assertFalse($result['remaining']);
    }

    public function testPresenceIsRecordedAndThrottled(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        $recorder = new UserPresenceRecorder($this->connection());
        $first = new DateTimeImmutable('2026-09-29 10:00:00');
        $recorder->record($user, $first);
        self::assertSame('2026-09-29 10:00:00', $this->lastSeen($user));

        $recorder->record($user, $first->modify('+10 seconds'));
        self::assertSame('2026-09-29 10:00:00', $this->lastSeen($user), 'throttled within the minute');

        $recorder->record($user, $first->modify('+2 minutes'));
        self::assertSame('2026-09-29 10:02:00', $this->lastSeen($user));
    }

    /** @return iterable<string, array{string}> */
    public static function activityTables(): iterable
    {
        foreach (['work_folder_task', 'work_folder_item', 'work_folder_link', 'work_folder_contact'] as $table) {
            yield $table => [$table];
        }
    }

    private function lastSeen(UserEntity $user): string
    {
        return (string) $this->connection()->fetchOne(
            'SELECT last_seen_at FROM `user` WHERE id = ?',
            [$user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }
}

<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Billing\Domain\Services\CreditReservationService;
use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class ReleaseExpiredCreditReservations
{
    public function __construct(
        private EntityManagerInterface $em,
        private ?WorkspaceRepositoryInterface $workspaces = null,
        private ?CreditReservationService $reservations = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $connection = $this->em->getConnection();
        $schema = $connection->createSchemaManager();
        if (!$schema->tablesExist(['credit_reservation'])) {
            return;
        }

        $now = new DateTimeImmutable();
        if ($schema->tablesExist(['conversation_generation_run'])) {
            $this->recoverStaleGenerationRuns($connection, $now);
        }

        $this->expireReservations($connection, $now);

        $reservationTable = $schema->introspectTable(
            'credit_reservation',
        );
        if ($reservationTable->hasColumn('provider_result')) {
            $this->purgeProviderResults($connection, $now);
        }
    }

    private function recoverStaleGenerationRuns(
        Connection $connection,
        DateTimeImmutable $now,
    ): void {
        $staleRuns = $connection->fetchFirstColumn(
            "SELECT id FROM conversation_generation_run WHERE status = 'running'"
                . ' AND (heartbeat_at < ? OR started_at < ?)',
            [
                $now->modify('-5 minutes')->format('Y-m-d H:i:s'),
                $now->modify('-1 hour')->format('Y-m-d H:i:s'),
            ],
        );

        foreach ($staleRuns as $runId) {
            $this->expireGenerationRunReservation(
                $connection,
                (string) $runId,
                $now,
            );
        }

        $connection->executeStatement(
            "UPDATE conversation_generation_run SET status = 'failed',"
                . ' active_conversation_id = NULL, finished_at = ?'
                . " WHERE status = 'running'"
                . ' AND (heartbeat_at < ? OR started_at < ?)',
            [
                $now->format('Y-m-d H:i:s'),
                $now->modify('-5 minutes')->format('Y-m-d H:i:s'),
                $now->modify('-1 hour')->format('Y-m-d H:i:s'),
            ],
        );
        $connection->executeStatement(
            "DELETE FROM conversation_generation_run WHERE status <> 'running'"
                . ' AND finished_at < ?',
            [$now->modify('-24 hours')->format('Y-m-d H:i:s')],
        );
    }

    private function expireGenerationRunReservation(
        Connection $connection,
        string $runId,
        DateTimeImmutable $now,
    ): void {
        $connection->executeStatement(
            "UPDATE credit_reservation SET expires_at = ?"
                . " WHERE correlation_id = ? AND status = 'reserved'",
            [
                $now->modify('-1 second')->format('Y-m-d H:i:s'),
                Uuid::fromBytes($runId)->toString(),
            ],
        );
    }

    private function expireReservations(
        Connection $connection,
        DateTimeImmutable $now,
    ): void {
        $rows = $connection->fetchAllAssociative(
            'SELECT id, workspace_id, estimated_credit_count, expiry_policy, status'
                . ' FROM credit_reservation'
                . " WHERE status IN ('reserved', 'executing') AND expires_at <= ?",
            [$now->format('Y-m-d H:i:s')],
        );

        foreach ($rows as $row) {
            $this->expireReservation($connection, $row);
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    private function expireReservation(
        Connection $connection,
        array $row,
    ): void {
        $reservationId = $this->binary($row['id']);
        $workspaceId = $this->binary($row['workspace_id']);

        if ($this->mustSettleEstimate($row)) {
            $this->settleEstimate($reservationId, $workspaceId);
            return;
        }

        $this->release($connection, $row, $reservationId, $workspaceId);
    }

    /**
     * @param array<string,mixed> $row
     */
    private function mustSettleEstimate(array $row): bool
    {
        return ($row['status'] ?? null) === 'executing'
            || ($row['expiry_policy'] ?? CreditReservationService::EXPIRY_RELEASE)
                === CreditReservationService::EXPIRY_SETTLE_ESTIMATE;
    }

    private function settleEstimate(
        string $reservationId,
        string $workspaceId,
    ): void {
        if ($this->workspaces === null || $this->reservations === null) {
            return;
        }

        try {
            $workspace = $this->workspaces->ofId(
                new Id(Uuid::fromBytes($workspaceId)->toString()),
            );
            $this->reservations->expire(
                Uuid::fromBytes($reservationId)->toString(),
                $workspace,
            );
        } catch (Throwable) {
            // Leave the reservation untouched for the next cron pass:
            // releasing an operation which may have reached a paid provider
            // would transfer the cost to the operator.
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    private function release(
        Connection $connection,
        array $row,
        string $reservationId,
        string $workspaceId,
    ): void {
        $connection->transactional(function (Connection $connection) use (
            $row,
            $reservationId,
            $workspaceId,
        ): void {
            $claimed = $connection->executeStatement(
                "UPDATE credit_reservation SET status = 'settling'"
                    . " WHERE id = ? AND status = 'reserved'",
                [$reservationId],
                [ParameterType::BINARY],
            );
            if ($claimed !== 1) {
                return;
            }

            $platform = strtolower($connection->getDatabasePlatform()::class);
            $clamp = str_contains($platform, 'sqlite') ? 'MAX' : 'GREATEST';
            $connection->executeStatement(
                "UPDATE workspace SET allocated_credit_count = {$clamp}(0,"
                    . ' COALESCE(allocated_credit_count, 0) - ?) WHERE id = ?',
                [$row['estimated_credit_count'], $workspaceId],
                [ParameterType::STRING, ParameterType::BINARY],
            );
            $connection->update('credit_reservation', [
                'status' => 'released',
                'settled_at' => (new DateTimeImmutable())->format(
                    'Y-m-d H:i:s',
                ),
            ], ['id' => $reservationId], ['id' => ParameterType::BINARY]);
        });
    }

    private function purgeProviderResults(
        Connection $connection,
        DateTimeImmutable $now,
    ): void {
        // Provider payloads are a short crash-recovery buffer, not a billing
        // archive. Successful paths clear them immediately; this bound also
        // scrubs terminal leftovers after an interrupted response/upsert retry.
        $connection->executeStatement(
            'UPDATE credit_reservation SET provider_result = NULL'
                . ' WHERE provider_result IS NOT NULL'
                . ' AND expires_at <= ?'
                . " AND status IN ('settled', 'released')",
            [$now->format('Y-m-d H:i:s')],
        );
    }

    private function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            return $contents === false ? '' : $contents;
        }

        return (string) $value;
    }
}

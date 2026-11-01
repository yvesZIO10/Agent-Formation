<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\ValueObjects\Quota;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The quotas of a workspace, in integers, counted by conditional UPDATEs: two
 * concurrent uses cannot both take the last of a quota. Counters live on the
 * workspace, not on the subscription, so that members and stored bytes survive
 * a renewal or a change of plan. Only the video seconds are a flow: they start
 * over with each usage window, on the first use of the window.
 */
class QuotaService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** False when the quota is reached or the workspace has no right left. Nothing is taken then. */
    public function consume(WorkspaceEntity $workspace, Quota $quota, int $amount): bool
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('A quota is consumed by a positive amount.');
        }

        $subscription = $workspace->getEntitledSubscription();
        if ($subscription === null) {
            return false;
        }

        $id = $workspace->getId()->getValue()->getBytes();
        $connection = $this->connection();
        $this->ensureCounters($connection, $id);

        if ($quota === Quota::VIDEO_SECONDS) {
            $end = $subscription->usageWindowEnd()->format('Y-m-d H:i:s');
            $connection->executeStatement(
                'UPDATE workspace_usage SET video_seconds = 0, window_end = ?'
                . ' WHERE workspace_id = ? AND (window_end IS NULL OR window_end <> ?)',
                [$end, $id, $end],
                [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
            );
        }

        $column = $quota->value;
        $cap = $quota->capOf($subscription->getPlan());
        $sql = "UPDATE workspace_usage SET $column = $column + ? WHERE workspace_id = ?";
        $params = [$amount, $id];
        $types = [ParameterType::INTEGER, ParameterType::BINARY];
        if ($cap !== null) {
            $sql .= " AND $column + ? <= ?";
            $params = [...$params, $amount, $cap];
            $types = [...$types, ParameterType::INTEGER, ParameterType::INTEGER];
        }

        return $connection->executeStatement($sql, $params, $types) === 1;
    }

    /**
     * Gives back what was consumed: a departure, a deleted file, or a run that
     * failed on our side, which costs the customer nothing. The caller releases
     * once. Never below zero.
     */
    public function release(WorkspaceEntity $workspace, Quota $quota, int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('A quota is released by a positive amount.');
        }

        $column = $quota->value;
        $this->connection()->executeStatement(
            "UPDATE workspace_usage SET $column = $column - LEAST($column, ?) WHERE workspace_id = ?",
            [$amount, $workspace->getId()->getValue()->getBytes()],
            [ParameterType::INTEGER, ParameterType::BINARY],
        );
    }

    /**
     * What the workspace has used, for reading. Writes nothing: a screen must
     * not start a counter, and a past window counts for nothing.
     *
     * @return array{members:int,storage_bytes:int,video_seconds:int}
     */
    public function usage(WorkspaceEntity $workspace): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT storage_bytes, video_seconds, window_end FROM workspace_usage WHERE workspace_id = ?',
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $window = $workspace->getEntitledSubscription()?->usageWindowEnd()->format('Y-m-d H:i:s');

        return [
            'members' => iterator_count($workspace->getUsers()),
            'storage_bytes' => (int) ($row['storage_bytes'] ?? 0),
            'video_seconds' => $row !== false && $row['window_end'] === $window ? (int) $row['video_seconds'] : 0,
        ];
    }

    /** The first use starts from the members really there. */
    private function ensureCounters(Connection $connection, string $id): void
    {
        $exists = $connection->fetchOne(
            'SELECT 1 FROM workspace_usage WHERE workspace_id = ?',
            [$id],
            [ParameterType::BINARY],
        );

        if ($exists === false) {
            $connection->executeStatement(
                'INSERT IGNORE INTO workspace_usage (workspace_id, members)'
                . " SELECT ?, COUNT(*) FROM workspace_membership WHERE workspace_id = ? AND status = 'active'",
                [$id, $id],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
        }
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}

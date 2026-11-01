<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Atomic reservation settlement, release and expiry policy application.
 */
final class CreditReservationSettlementService
{
    public function __construct(
        private CreditReservationInfrastructure $infrastructure,
        private CreditReservationUuidCodec $uuids,
    ) {
    }

    public function settle(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        CreditCount $actual,
        Model $model,
    ): void {
        if ($reservation === null) {
            $this->infrastructure->billing->consume(
                $workspace,
                $actual,
                $model,
            );
            return;
        }

        $this->transition(
            $this->reservationId($reservation),
            $workspace,
            'settled',
            function (array $row) use (
                $workspace,
                $actual,
                $model,
            ): void {
                $this->commitUsage(
                    $row,
                    $workspace,
                    $actual,
                    $model,
                );
            },
            $actual,
        );
    }

    public function release(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): void {
        if ($reservation === null) {
            return;
        }

        $this->transition(
            $this->reservationId($reservation),
            $workspace,
            'released',
            function (array $row) use ($workspace): void {
                $estimated = (float) $row[
                    'estimated_credit_count'
                ];
                if ($estimated <= 0) {
                    return;
                }
                $this->infrastructure->billing->release(
                    $workspace,
                    new CreditCount($estimated),
                    new Model((string) $row['model']),
                );
            },
        );
    }

    public function expire(
        string|CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): void {
        $reservationId = $this->reservationId($reservation);
        $row = $this->infrastructure->entityManager
            ->getConnection()
            ->fetchAssociative(
                'SELECT estimated_credit_count, model,'
                    . ' expiry_policy, status'
                    . ' FROM credit_reservation'
                    . ' WHERE id = ? AND workspace_id = ?',
                [
                    $this->uuids->bytes($reservationId),
                    $this->uuids->bytes(
                        (string) $workspace->getId(),
                    ),
                ],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
        if ($row === false) {
            return;
        }

        $providerCalled = ($row['status'] ?? null) === 'executing';
        $settleEstimate = (
            $row['expiry_policy']
            ?? CreditReservationService::EXPIRY_RELEASE
        ) === CreditReservationService::EXPIRY_SETTLE_ESTIMATE;
        if ($providerCalled || $settleEstimate) {
            $this->settle(
                $reservationId,
                $workspace,
                new CreditCount(
                    (float) $row['estimated_credit_count'],
                ),
                new Model((string) $row['model']),
            );
            return;
        }

        $this->release($reservationId, $workspace);
    }

    /**
     * @param array<string,mixed> $row
     */
    private function commitUsage(
        array $row,
        WorkspaceEntity $workspace,
        CreditCount $actual,
        Model $model,
    ): void {
        $estimated = (float) $row['estimated_credit_count'];
        if ($estimated <= 0) {
            return;
        }
        $actualValue = (float) $actual->value;
        if ($actualValue > $estimated) {
            $this->infrastructure->logger?->warning(
                'credit_reservation.estimate_exceeded',
                [
                    'workspace_id' => (string) $workspace->getId(),
                    'estimated_credit_count' => $estimated,
                    'actual_credit_count' => $actualValue,
                    'model' => $model->value,
                ],
            );
        }

        $this->infrastructure->billing->release(
            $workspace,
            new CreditCount($estimated),
            new Model((string) $row['model']),
        );
        $this->infrastructure->billing->consume(
            $workspace,
            $actual,
            $model,
        );
    }

    /**
     * @param callable(array<string,mixed>):void $mutate
     */
    private function transition(
        string $reservationId,
        WorkspaceEntity $workspace,
        string $status,
        callable $mutate,
        ?CreditCount $actual = null,
    ): void {
        $connection = $this->infrastructure
            ->entityManager
            ->getConnection();
        $connection->transactional(
            function (Connection $connection) use (
                $reservationId,
                $workspace,
                $status,
                $mutate,
                $actual,
            ): void {
                $this->transitionOwned(
                    $connection,
                    $reservationId,
                    $workspace,
                    $status,
                    $mutate,
                    $actual,
                );
            },
        );
    }

    /**
     * @param callable(array<string,mixed>):void $mutate
     */
    private function transitionOwned(
        Connection $connection,
        string $reservationId,
        WorkspaceEntity $workspace,
        string $status,
        callable $mutate,
        ?CreditCount $actual,
    ): void {
        $reservationBytes = $this->uuids->bytes($reservationId);
        $workspaceBytes = $this->uuids->bytes(
            (string) $workspace->getId(),
        );
        $claimed = $connection->executeStatement(
            "UPDATE credit_reservation SET status = 'settling'"
                . ' WHERE id = ? AND workspace_id = ?'
                . " AND status IN ('reserved', 'executing')",
            [$reservationBytes, $workspaceBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($claimed !== 1) {
            return;
        }

        $row = $connection->fetchAssociative(
            'SELECT estimated_credit_count, model'
                . ' FROM credit_reservation'
                . ' WHERE id = ? AND workspace_id = ?',
            [$reservationBytes, $workspaceBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            return;
        }

        $this->infrastructure->lockWorkspace($workspace);
        $mutate($row);
        $this->infrastructure->entityManager->flush();
        $connection->update(
            'credit_reservation',
            [
                'status' => $status,
                'actual_credit_count' => $actual?->value,
                'settled_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $reservationBytes],
            ['id' => ParameterType::BINARY],
        );
    }

    private function reservationId(
        string|CreditReservationHandle $reservation,
    ): string {
        return $reservation instanceof CreditReservationHandle
            ? $reservation->reservationId
            : $reservation;
    }
}

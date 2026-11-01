<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use RuntimeException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Durable provider-call claim and replay payload storage.
 */
final class CreditReservationResultStore
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CreditReservationUuidCodec $uuids,
    ) {
    }

    public function claim(
        string|CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): bool {
        $fingerprint = $reservation instanceof CreditReservationHandle
            ? $reservation->requestFingerprint
            : null;
        $fingerprintClause = $fingerprint === null
            ? ''
            : ' AND request_fingerprint = ?';
        $parameters = [
            $this->reservationBytes($reservation),
            $this->workspaceBytes($workspace),
        ];
        $types = [
            ParameterType::BINARY,
            ParameterType::BINARY,
        ];
        if ($fingerprint !== null) {
            $parameters[] = $fingerprint;
            $types[] = ParameterType::STRING;
        }

        return $this->entityManager
            ->getConnection()
            ->executeStatement(
                "UPDATE credit_reservation SET status = 'executing'"
                    . ' WHERE id = ? AND workspace_id = ?'
                    . " AND status = 'reserved'"
                    . $fingerprintClause,
                $parameters,
                $types,
            ) === 1;
    }

    /**
     * @param array<string,mixed> $result
     * @throws JsonException
     */
    public function store(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        array $result,
    ): void {
        if ($reservation === null) {
            return;
        }

        $stored = $this->entityManager
            ->getConnection()
            ->executeStatement(
                'UPDATE credit_reservation SET provider_result = ?'
                    . ' WHERE id = ? AND workspace_id = ?'
                    . " AND status = 'executing'",
                [
                    json_encode($result, JSON_THROW_ON_ERROR),
                    $this->reservationBytes($reservation),
                    $this->workspaceBytes($workspace),
                ],
                [
                    ParameterType::STRING,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                ],
            );
        if ($stored !== 1) {
            throw new RuntimeException(
                'Unable to persist the claimed provider result.',
            );
        }
    }

    /**
     * @return null|array<string,mixed>
     * @throws JsonException
     */
    public function result(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?array {
        if ($reservation === null) {
            return null;
        }

        $encoded = $this->entityManager
            ->getConnection()
            ->fetchOne(
                'SELECT provider_result FROM credit_reservation'
                    . ' WHERE id = ? AND workspace_id = ?',
                [
                    $this->reservationBytes($reservation),
                    $this->workspaceBytes($workspace),
                ],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
        if (!is_string($encoded) || $encoded === '') {
            return null;
        }

        $decoded = json_decode(
            $encoded,
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return is_array($decoded) ? $decoded : null;
    }

    public function status(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?string {
        if ($reservation === null) {
            return null;
        }

        $status = $this->entityManager
            ->getConnection()
            ->fetchOne(
                'SELECT status FROM credit_reservation'
                    . ' WHERE id = ? AND workspace_id = ?',
                [
                    $this->reservationBytes($reservation),
                    $this->workspaceBytes($workspace),
                ],
                [ParameterType::BINARY, ParameterType::BINARY],
            );

        return is_string($status) ? $status : null;
    }

    public function clear(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): void {
        if ($reservation === null) {
            return;
        }

        $this->entityManager
            ->getConnection()
            ->executeStatement(
                'UPDATE credit_reservation SET provider_result = NULL'
                    . ' WHERE id = ? AND workspace_id = ?',
                [
                    $this->reservationBytes($reservation),
                    $this->workspaceBytes($workspace),
                ],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
    }

    private function reservationBytes(
        string|CreditReservationHandle $reservation,
    ): string {
        return $this->uuids->bytes(
            $reservation instanceof CreditReservationHandle
                ? $reservation->reservationId
                : $reservation,
        );
    }

    private function workspaceBytes(
        WorkspaceEntity $workspace,
    ): string {
        return $this->uuids->bytes((string) $workspace->getId());
    }
}

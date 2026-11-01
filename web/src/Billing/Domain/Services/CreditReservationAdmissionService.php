<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

/**
 * Atomic idempotent admission and legacy reservation reconciliation.
 */
final class CreditReservationAdmissionService
{
    public function __construct(
        private CreditReservationInfrastructure $infrastructure,
        private CreditReservationUuidCodec $uuids,
    ) {
    }

    public function admit(
        CreditReservationRequest $request,
    ): CreditReservationHandle {
        $connection = $this->infrastructure
            ->entityManager
            ->getConnection();

        /** @var CreditReservationHandle $handle */
        $handle = $connection->transactional(
            function (Connection $connection) use (
                $request,
            ): CreditReservationHandle {
                $this->infrastructure->lockWorkspace($request->workspace);
                $workspaceBytes = $this->uuids->bytes(
                    (string) $request->workspace->getId(),
                );
                $existing = $this->findExisting(
                    $connection,
                    $workspaceBytes,
                    $request,
                );

                if ($existing !== false) {
                    return $this->replay(
                        $connection,
                        $existing,
                        $request,
                    );
                }

                return $this->create(
                    $connection,
                    $workspaceBytes,
                    $request,
                );
            },
        );

        return $handle;
    }

    /**
     * @return array<string,mixed>|false
     */
    private function findExisting(
        Connection $connection,
        string $workspaceBytes,
        CreditReservationRequest $request,
    ): array|false {
        return $connection->fetchAssociative(
            'SELECT id, model, estimated_credit_count, status, expires_at,'
                . ' expiry_policy, request_fingerprint'
                . ' FROM credit_reservation'
                . ' WHERE workspace_id = ?'
                . ' AND correlation_id = ? AND operation = ?',
            [
                $workspaceBytes,
                $request->correlationId,
                $request->operation,
            ],
            [
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
            ],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    private function replay(
        Connection $connection,
        array $row,
        CreditReservationRequest $request,
    ): CreditReservationHandle {
        $fingerprint = (string) (
            $row['request_fingerprint']
            ?? ''
        );
        if (
            $fingerprint === ''
            || $fingerprint === CreditReservationRequest::LEGACY_FINGERPRINT
        ) {
            return $this->replayLegacy(
                $connection,
                $row,
                $request,
            );
        }
        if ($fingerprint !== $request->fingerprint) {
            throw new InvalidArgumentException(
                'Reservation idempotency fingerprint mismatch.',
            );
        }
        if (($row['status'] ?? null) === 'released') {
            return $this->reactivate(
                $connection,
                $row,
                $request,
            );
        }

        return $this->handleFromRow(
            $row,
            $request,
            CreditReservationHandleState::REPLAYED,
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    private function replayLegacy(
        Connection $connection,
        array $row,
        CreditReservationRequest $request,
    ): CreditReservationHandle {
        $status = (string) ($row['status'] ?? '');
        $legacyEstimate = new CreditCount(
            (float) $row['estimated_credit_count'],
        );
        $legacyModel = new Model((string) $row['model']);
        $mustSettle = $this->mustSettleLegacy($row, $status);

        if ($status === 'reserved' && !$mustSettle) {
            $this->releaseLegacy(
                $request,
                $legacyEstimate,
                $legacyModel,
            );

            return $this->reactivate(
                $connection,
                $row,
                $request,
            );
        }
        if ($mustSettle) {
            return $this->settleLegacy(
                $connection,
                $row,
                $request,
                $legacyEstimate,
                $legacyModel,
            );
        }
        if ($status === 'settled') {
            return $this->upgradeSettled(
                $connection,
                $row,
                $request,
            );
        }
        if ($status === 'released') {
            return $this->reactivate(
                $connection,
                $row,
                $request,
            );
        }

        throw new InvalidArgumentException(
            'Legacy active reservation cannot be replayed safely.',
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    private function mustSettleLegacy(
        array $row,
        string $status,
    ): bool {
        if ($status === 'executing') {
            return true;
        }

        return $status === 'reserved'
            && (
                $row['expiry_policy']
                    ?? CreditReservationService::EXPIRY_RELEASE
            ) === CreditReservationService::EXPIRY_SETTLE_ESTIMATE;
    }

    private function releaseLegacy(
        CreditReservationRequest $request,
        CreditCount $estimate,
        Model $model,
    ): void {
        $this->infrastructure->billing->release(
            $request->workspace,
            $estimate,
            $model,
        );
        $this->infrastructure->entityManager->flush();
    }

    /**
     * @param array<string,mixed> $row
     */
    private function settleLegacy(
        Connection $connection,
        array $row,
        CreditReservationRequest $request,
        CreditCount $estimate,
        Model $model,
    ): CreditReservationHandle {
        $this->infrastructure->billing->release(
            $request->workspace,
            $estimate,
            $model,
        );
        $this->infrastructure->billing->consume(
            $request->workspace,
            $estimate,
            $model,
        );
        $this->infrastructure->entityManager->flush();
        $connection->update(
            'credit_reservation',
            [
                'status' => 'settled',
                'actual_credit_count' => $estimate->value,
                'request_fingerprint' => $request->fingerprint,
                'settled_at' => $request->timing->createdAt->format(
                    'Y-m-d H:i:s',
                ),
            ],
            ['id' => $this->uuids->rowBytes($row['id'])],
            ['id' => ParameterType::BINARY],
        );
        $row['status'] = 'settled';
        $row['request_fingerprint'] = $request->fingerprint;

        return $this->handleFromRow(
            $row,
            $request,
            CreditReservationHandleState::REPLAYED,
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    private function upgradeSettled(
        Connection $connection,
        array $row,
        CreditReservationRequest $request,
    ): CreditReservationHandle {
        $connection->update(
            'credit_reservation',
            ['request_fingerprint' => $request->fingerprint],
            ['id' => $this->uuids->rowBytes($row['id'])],
            ['id' => ParameterType::BINARY],
        );
        $row['request_fingerprint'] = $request->fingerprint;

        return $this->handleFromRow(
            $row,
            $request,
            CreditReservationHandleState::REPLAYED,
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    private function reactivate(
        Connection $connection,
        array $row,
        CreditReservationRequest $request,
    ): CreditReservationHandle {
        $this->reserveCredits($request);
        $binaryId = $this->uuids->rowBytes($row['id']);
        $connection->update(
            'credit_reservation',
            [
                'model' => $request->model->value,
                'estimated_credit_count' => $request->estimate->value,
                'actual_credit_count' => null,
                'status' => 'reserved',
                'expiry_policy' => $request->expiryPolicy,
                'request_fingerprint' => $request->fingerprint,
                'provider_result' => null,
                'created_at' => $request->timing->createdAt->format(
                    'Y-m-d H:i:s',
                ),
                'expires_at' => $request->timing->expiresAt->format(
                    'Y-m-d H:i:s',
                ),
                'settled_at' => null,
            ],
            ['id' => $binaryId],
            ['id' => ParameterType::BINARY],
        );

        return new CreditReservationHandle(
            $this->uuids->fromBytes($binaryId),
            $request->estimate,
            $request->model,
            $request->operation,
            $request->correlationId,
            $request->expiryPolicy,
            $request->fingerprint,
            new CreditReservationHandleState(
                expiresAt: $request->timing->expiresAt,
            ),
        );
    }

    private function create(
        Connection $connection,
        string $workspaceBytes,
        CreditReservationRequest $request,
    ): CreditReservationHandle {
        $this->reserveCredits($request);
        $connection->insert(
            'credit_reservation',
            [
                'id' => $request->identifier->bytes,
                'workspace_id' => $workspaceBytes,
                'correlation_id' => $request->correlationId,
                'operation' => $request->operation,
                'model' => $request->model->value,
                'estimated_credit_count' => $request->estimate->value,
                'status' => 'reserved',
                'expiry_policy' => $request->expiryPolicy,
                'request_fingerprint' => $request->fingerprint,
                'created_at' => $request->timing->createdAt->format(
                    'Y-m-d H:i:s',
                ),
                'expires_at' => $request->timing->expiresAt->format(
                    'Y-m-d H:i:s',
                ),
            ],
            [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
            ],
        );

        return new CreditReservationHandle(
            $request->identifier->value,
            $request->estimate,
            $request->model,
            $request->operation,
            $request->correlationId,
            $request->expiryPolicy,
            $request->fingerprint,
            new CreditReservationHandleState(
                expiresAt: $request->timing->expiresAt,
            ),
        );
    }

    private function reserveCredits(
        CreditReservationRequest $request,
    ): void {
        if ((float) $request->estimate->value > 0) {
            $this->infrastructure->billing->reserve(
                $request->workspace,
                $request->estimate,
                $request->model,
            );
        }
        $this->infrastructure->entityManager->flush();
    }

    /**
     * @param array<string,mixed> $row
     */
    private function handleFromRow(
        array $row,
        CreditReservationRequest $request,
        string $origin,
    ): CreditReservationHandle {
        return new CreditReservationHandle(
            $this->uuids->fromBytes($row['id']),
            new CreditCount((float) $row['estimated_credit_count']),
            new Model((string) $row['model']),
            $request->operation,
            $request->correlationId,
            (string) (
                $row['expiry_policy']
                ?? CreditReservationService::EXPIRY_RELEASE
            ),
            (string) $row['request_fingerprint'],
            new CreditReservationHandleState(
                (string) $row['status'],
                $origin,
                $request->timing->replayExpiry(
                    $row['expires_at'] ?? null,
                ),
            ),
        );
    }
}

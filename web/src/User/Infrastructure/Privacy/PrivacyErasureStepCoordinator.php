<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\UuidFactory;
use RuntimeException;
use User\Application\Privacy\PrivacyErasureStatus;
use User\Application\Privacy\PrivacyErasureStep;
use User\Application\Privacy\PrivacyGovernanceDecision;

final class PrivacyErasureStepCoordinator
{
    private UuidFactory $uuids;

    public function __construct(private Connection $connection)
    {
        $this->uuids = new UuidFactory();
    }

    /** @return list<string> */
    public function runnableRequestIds(int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $now = new DateTimeImmutable();
        $rows = $this->connection->fetchFirstColumn(
            'SELECT r.id FROM privacy_erasure_request r'
            . ' WHERE EXISTS ('
            . ' SELECT 1 FROM privacy_erasure_outbox audit_item'
            . ' WHERE audit_item.request_id = r.id'
            . " AND audit_item.status = 'completed'"
            . " AND audit_item.error_code = 'audit_pending')"
            . ' OR r.status IN (?, ?) OR ('
            . ' r.status IN (?, ?, ?) AND EXISTS ('
            . ' SELECT 1 FROM privacy_erasure_outbox item'
            . ' WHERE item.request_id = r.id'
            . " AND item.status <> 'completed'"
            . ' AND item.sequence_no = ('
            . ' SELECT MIN(next_item.sequence_no)'
            . ' FROM privacy_erasure_outbox next_item'
            . ' WHERE next_item.request_id = r.id'
            . " AND next_item.status <> 'completed')"
            . " AND ((item.status IN ('pending', 'failed')"
            . ' AND item.available_at <= ?) OR ('
            . " item.status = 'running' AND item.locked_at < ?))))"
            . ' ORDER BY r.updated_at ASC LIMIT ' . $limit,
            [
                PrivacyErasureStatus::BLOCKED->value,
                PrivacyErasureStatus::HELD->value,
                PrivacyErasureStatus::QUEUED->value,
                PrivacyErasureStatus::PROCESSING->value,
                PrivacyErasureStatus::FAILED->value,
                $now->format('Y-m-d H:i:s'),
                $now->modify('-15 minutes')->format('Y-m-d H:i:s'),
            ]
        );

        return array_map(
            fn(mixed $rowId): string => $this->uuids
                ->fromBytes($this->binary($rowId))
                ->toString(),
            $rows,
        );
    }

    public function applyGovernance(
        string $requestId,
        PrivacyGovernanceDecision $decision,
    ): bool {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $criteria = ['id' => $this->requestBytes($requestId)];
        $types = ['id' => ParameterType::BINARY];
        if ($decision->allowed) {
            $this->connection->update(
                'privacy_erasure_request',
                [
                    'policy_version' => $decision->policyVersion,
                    'updated_at' => $now,
                ],
                $criteria,
                $types
            );
            return true;
        }

        $status = $decision->legalHold
            ? PrivacyErasureStatus::HELD
            : PrivacyErasureStatus::BLOCKED;
        $this->connection->update(
            'privacy_erasure_request',
            [
                'status' => $status->value,
                'policy_version' => $decision->policyVersion,
                'updated_at' => $now,
                'failure_code' => null,
            ],
            $criteria,
            $types
        );
        return false;
    }

    public function claimNextStep(string $requestId): ?PrivacyErasureStep
    {
        $requestBytes = $this->requestBytes($requestId);
        $now = new DateTimeImmutable();

        return $this->connection->transactional(
            function (Connection $connection) use (
                $requestBytes,
                $now,
            ): ?PrivacyErasureStep {
                $this->lockRequest($connection, $requestBytes);
                if ($this->hasActiveLegalHold($connection, $requestBytes, $now)) {
                    $this->markHeld($connection, $requestBytes, $now);
                    return null;
                }

                $this->recoverExpiredLease($connection, $requestBytes, $now);
                $row = $this->nextStepRow($connection, $requestBytes);
                if ($row === null || $row['status'] === 'running') {
                    return null;
                }
                if (!$this->claimRow($connection, $row, $now)) {
                    return null;
                }

                $this->markProcessing($connection, $requestBytes, $now);
                return $this->step((string) $row['step']);
            }
        );
    }

    public function completeStep(
        string $requestId,
        PrivacyErasureStep $step,
    ): void {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $completed = $this->connection->executeStatement(
            "UPDATE privacy_erasure_outbox SET status = 'completed',"
            . " completed_at = ?, locked_at = NULL, error_code = 'audit_pending'"
            . " WHERE request_id = ? AND step = ? AND status = 'running'",
            [$now, $this->requestBytes($requestId), $step->value],
            [
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
            ]
        );
        if ($completed !== 1) {
            throw new RuntimeException('Privacy erasure step completion was lost.');
        }
        $this->touch($requestId);
    }

    public function pendingStepAudit(string $requestId): ?PrivacyErasureStep
    {
        $value = $this->connection->fetchOne(
            'SELECT step FROM privacy_erasure_outbox'
            . " WHERE request_id = ? AND status = 'completed'"
            . " AND error_code = 'audit_pending'"
            . ' ORDER BY sequence_no ASC LIMIT 1',
            [$this->requestBytes($requestId)],
            [ParameterType::BINARY]
        );

        return $value === false ? null : $this->step((string) $value);
    }

    public function acknowledgeStepAudit(
        string $requestId,
        PrivacyErasureStep $step,
    ): void {
        $this->connection->executeStatement(
            'UPDATE privacy_erasure_outbox SET error_code = NULL'
            . " WHERE request_id = ? AND step = ? AND status = 'completed'"
            . " AND error_code = 'audit_pending'",
            [$this->requestBytes($requestId), $step->value],
            [ParameterType::BINARY, ParameterType::STRING]
        );
        $this->touch($requestId);
    }

    public function failStep(
        string $requestId,
        PrivacyErasureStep $step,
        string $errorCode,
    ): void {
        $now = new DateTimeImmutable();
        $safeCode = preg_replace('/[^a-z0-9_]/', '_', strtolower($errorCode));
        $safeCode = substr((string) $safeCode, 0, 64);
        $requestBytes = $this->requestBytes($requestId);

        $this->connection->transactional(
            function (Connection $connection) use (
                $requestBytes,
                $step,
                $safeCode,
                $now,
            ): void {
                $failed = $connection->executeStatement(
                    "UPDATE privacy_erasure_outbox SET status = 'failed',"
                    . ' available_at = ?, locked_at = NULL, error_code = ?'
                    . " WHERE request_id = ? AND step = ? AND status = 'running'",
                    [
                        $now->modify('+1 minute')->format('Y-m-d H:i:s'),
                        $safeCode,
                        $requestBytes,
                        $step->value,
                    ],
                    [
                        ParameterType::STRING,
                        ParameterType::STRING,
                        ParameterType::BINARY,
                        ParameterType::STRING,
                    ]
                );
                if ($failed !== 1) {
                    return;
                }
                $connection->update(
                    'privacy_erasure_request',
                    [
                        'status' => PrivacyErasureStatus::FAILED->value,
                        'failure_code' => $safeCode,
                        'updated_at' => $now->format('Y-m-d H:i:s'),
                    ],
                    ['id' => $requestBytes],
                    ['id' => ParameterType::BINARY]
                );
            }
        );
    }

    private function lockRequest(Connection $connection, string $requestId): void
    {
        $locked = $connection->executeStatement(
            'UPDATE privacy_erasure_request'
            . ' SET lock_version = lock_version + 1 WHERE id = ?',
            [$requestId],
            [ParameterType::BINARY]
        );
        if ($locked !== 1) {
            throw new RuntimeException('Privacy erasure request is unavailable.');
        }
    }

    private function hasActiveLegalHold(
        Connection $connection,
        string $requestId,
        DateTimeImmutable $now,
    ): bool {
        return $connection->fetchOne(
            'SELECT 1 FROM privacy_legal_hold hold_record'
            . ' INNER JOIN privacy_erasure_request request_record'
            . ' ON request_record.subject_digest = hold_record.subject_digest'
            . ' WHERE request_record.id = ?'
            . ' AND hold_record.is_active = 1'
            . ' AND (hold_record.expires_at IS NULL'
            . ' OR hold_record.expires_at > ?) LIMIT 1',
            [$requestId, $now->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::STRING]
        ) !== false;
    }

    private function markHeld(
        Connection $connection,
        string $requestId,
        DateTimeImmutable $now,
    ): void {
        $connection->update(
            'privacy_erasure_request',
            [
                'status' => PrivacyErasureStatus::HELD->value,
                'failure_code' => null,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ],
            ['id' => $requestId],
            ['id' => ParameterType::BINARY]
        );
    }

    private function recoverExpiredLease(
        Connection $connection,
        string $requestId,
        DateTimeImmutable $now,
    ): void {
        $connection->executeStatement(
            "UPDATE privacy_erasure_outbox SET status = 'failed',"
            . ' locked_at = NULL, error_code = ?'
            . " WHERE request_id = ? AND status = 'running'"
            . ' AND locked_at < ?',
            [
                'worker_lease_expired',
                $requestId,
                $now->modify('-15 minutes')->format('Y-m-d H:i:s'),
            ],
            [
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
            ]
        );
    }

    /** @return array<string,mixed>|null */
    private function nextStepRow(
        Connection $connection,
        string $requestId,
    ): ?array {
        $row = $connection->fetchAssociative(
            'SELECT id, step, status FROM privacy_erasure_outbox'
            . " WHERE request_id = ? AND status <> 'completed'"
            . ' ORDER BY sequence_no ASC LIMIT 1',
            [$requestId],
            [ParameterType::BINARY]
        );
        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $row */
    private function claimRow(
        Connection $connection,
        array $row,
        DateTimeImmutable $now,
    ): bool {
        return $connection->executeStatement(
            "UPDATE privacy_erasure_outbox SET status = 'running',"
            . ' attempts = attempts + 1, locked_at = ?, error_code = NULL'
            . " WHERE id = ? AND status IN ('pending', 'failed')"
            . ' AND available_at <= ?',
            [
                $now->format('Y-m-d H:i:s'),
                $this->binary($row['id']),
                $now->format('Y-m-d H:i:s'),
            ],
            [
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
            ]
        ) === 1;
    }

    private function markProcessing(
        Connection $connection,
        string $requestId,
        DateTimeImmutable $now,
    ): void {
        $connection->update(
            'privacy_erasure_request',
            [
                'status' => PrivacyErasureStatus::PROCESSING->value,
                'updated_at' => $now->format('Y-m-d H:i:s'),
                'failure_code' => null,
            ],
            ['id' => $requestId],
            ['id' => ParameterType::BINARY]
        );
    }

    private function step(string $value): PrivacyErasureStep
    {
        return match ($value) {
            'governance' => PrivacyErasureStep::GOVERNANCE,
            'cancel_subscriptions' => PrivacyErasureStep::CANCEL_SUBSCRIPTIONS,
            'delete_embeddings' => PrivacyErasureStep::DELETE_EMBEDDINGS,
            'delete_files' => PrivacyErasureStep::DELETE_FILES,
            'delete_private_data' => PrivacyErasureStep::DELETE_PRIVATE_DATA,
            'anonymize_shared_and_subject' =>
                PrivacyErasureStep::ANONYMIZE_SHARED_AND_SUBJECT,
            'finalize' => PrivacyErasureStep::FINALIZE,
            default => throw new RuntimeException(
                'Unknown privacy erasure step.'
            ),
        };
    }

    private function touch(string $requestId): void
    {
        $this->connection->update(
            'privacy_erasure_request',
            ['updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s')],
            ['id' => $this->requestBytes($requestId)],
            ['id' => ParameterType::BINARY]
        );
    }

    private function requestBytes(string $requestId): string
    {
        return $this->uuids->fromString($requestId)->getBytes();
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

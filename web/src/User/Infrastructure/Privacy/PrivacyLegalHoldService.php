<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Ramsey\Uuid\UuidFactory;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

final class PrivacyLegalHoldService
{
    private UuidFactory $uuids;

    public function __construct(
        private Connection $connection,
        private PrivacySubjectHasher $hasher,
        private SecurityAuditTrail $audit,
    ) {
        $this->uuids = new UuidFactory();
    }

    public function apply(
        UserEntity $subject,
        UserEntity $actor,
        string $reasonCode,
        string $policyVersion,
    ): bool {
        $this->assertAdmin($actor);
        $reasonCode = $this->code($reasonCode, 'legal hold reason');
        $policyVersion = $this->code($policyVersion, 'retention policy');
        $digest = $this->hasher->forUser($subject);
        $now = new DateTimeImmutable();

        try {
            return $this->applyOnce(
                $subject,
                $actor,
                $reasonCode,
                $policyVersion,
                $digest,
                $now,
            );
        } catch (UniqueConstraintViolationException) {
            try {
                return $this->applyOnce(
                    $subject,
                    $actor,
                    $reasonCode,
                    $policyVersion,
                    $digest,
                    $now,
                );
            } catch (UniqueConstraintViolationException $error) {
                throw new RuntimeException(
                    'Concurrent legal hold application did not converge.',
                    previous: $error,
                );
            }
        }
    }

    private function applyOnce(
        UserEntity $subject,
        UserEntity $actor,
        string $reasonCode,
        string $policyVersion,
        string $digest,
        DateTimeImmutable $now,
    ): bool {
        return $this->connection->transactional(
            function (Connection $connection) use (
                $subject,
                $actor,
                $reasonCode,
                $policyVersion,
                $digest,
                $now,
            ): bool {
                $this->lockErasureSubject($connection, $digest);
                $this->assertNoRunningErasure($connection, $digest);
                $this->lockHoldRecord($connection, $digest);
                $current = $connection->fetchAssociative(
                    'SELECT id, reason_code, policy_version, is_active,'
                    . ' expires_at FROM privacy_legal_hold'
                    . ' WHERE subject_digest = ? LIMIT 1',
                    [$digest]
                );
                if ($current !== false && $this->isActive($current, $now)) {
                    if (
                        hash_equals(
                            (string) $current['reason_code'],
                            $reasonCode
                        )
                        && hash_equals(
                            (string) $current['policy_version'],
                            $policyVersion
                        )
                    ) {
                        return false;
                    }
                    throw new RuntimeException(
                        'A different legal hold is already active.'
                    );
                }

                $values = [
                    'reason_code' => $reasonCode,
                    'policy_version' => $policyVersion,
                    'is_active' => true,
                    'decided_at' => $now->format('Y-m-d H:i:s'),
                    'expires_at' => null,
                    'released_at' => null,
                ];
                if ($current === false) {
                    $connection->insert('privacy_legal_hold', [
                        'id' => $this->uuids->uuid4()->getBytes(),
                        'subject_digest' => $digest,
                        ...$values,
                    ], [
                        'id' => ParameterType::BINARY,
                        'is_active' => ParameterType::BOOLEAN,
                    ]);
                }
                if ($current !== false) {
                    $connection->update(
                        'privacy_legal_hold',
                        $values,
                        ['id' => $this->binary($current['id'])],
                        [
                            'is_active' => ParameterType::BOOLEAN,
                            'id' => ParameterType::BINARY,
                        ]
                    );
                }
                $this->record(
                    'applied',
                    $subject,
                    $actor,
                    $reasonCode,
                    $policyVersion,
                );
                return true;
            }
        );
    }

    public function release(UserEntity $subject, UserEntity $actor): bool
    {
        $this->assertAdmin($actor);
        $digest = $this->hasher->forUser($subject);
        $now = new DateTimeImmutable();

        return $this->connection->transactional(
            function (Connection $connection) use (
                $subject,
                $actor,
                $digest,
                $now,
            ): bool {
                $this->lockHoldRecord($connection, $digest);
                $current = $connection->fetchAssociative(
                    'SELECT reason_code, policy_version'
                    . ' FROM privacy_legal_hold'
                    . ' WHERE subject_digest = ? AND is_active = 1 LIMIT 1',
                    [$digest]
                );
                if ($current === false) {
                    return false;
                }

                $connection->executeStatement(
                    'UPDATE privacy_legal_hold SET is_active = 0,'
                    . ' released_at = ?'
                    . ' WHERE subject_digest = ? AND is_active = 1',
                    [$now->format('Y-m-d H:i:s'), $digest]
                );
                $this->record(
                    'released',
                    $subject,
                    $actor,
                    (string) $current['reason_code'],
                    (string) $current['policy_version'],
                );

                return true;
            }
        );
    }

    private function record(
        string $outcome,
        UserEntity $subject,
        UserEntity $actor,
        string $reasonCode,
        string $policyVersion,
    ): void {
        $this->audit->recordBestEffort(
            'privacy.legal_hold',
            $outcome,
            'admin',
            (string) $actor->getId()->getValue(),
            'account',
            (string) $subject->getId()->getValue(),
            metadata: [
                'policy_version' => $policyVersion,
                'reason_code' => $reasonCode,
            ],
        );
    }

    private function lockErasureSubject(
        Connection $connection,
        string $digest,
    ): void {
        // A real write is portable across MySQL and SQLite: it serializes the
        // hold decision with claimNextStep without relying on SELECT FOR UPDATE.
        $connection->executeStatement(
            'UPDATE privacy_erasure_request'
            . ' SET lock_version = lock_version + 1 WHERE subject_digest = ?',
            [$digest]
        );
    }

    private function lockHoldRecord(
        Connection $connection,
        string $digest,
    ): void {
        $connection->executeStatement(
            'UPDATE privacy_legal_hold SET subject_digest = subject_digest'
            . ' WHERE subject_digest = ?',
            [$digest]
        );
    }

    private function assertNoRunningErasure(
        Connection $connection,
        string $digest,
    ): void {
        $running = $connection->fetchOne(
            'SELECT 1 FROM privacy_erasure_outbox item'
            . ' INNER JOIN privacy_erasure_request request_record'
            . ' ON request_record.id = item.request_id'
            . ' WHERE request_record.subject_digest = ?'
            . " AND item.status = 'running' LIMIT 1",
            [$digest]
        );
        if ($running !== false) {
            throw new RuntimeException(
                'A legal hold cannot be applied while an erasure step is running.'
            );
        }
    }

    /** @param array<string,mixed> $row */
    private function isActive(array $row, DateTimeImmutable $now): bool
    {
        if (!(bool) $row['is_active']) {
            return false;
        }

        $expiresAt = $row['expires_at'] ?? null;
        return $expiresAt === null
            || (string) $expiresAt > $now->format('Y-m-d H:i:s');
    }

    private function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            return $contents === false ? '' : $contents;
        }

        return (string) $value;
    }

    private function assertAdmin(UserEntity $actor): void
    {
        if ($actor->getRole() !== Role::ADMIN) {
            throw new InvalidArgumentException(
                'A legal hold requires an administrator actor.'
            );
        }
    }

    private function code(string $value, string $label): string
    {
        $value = trim($value);
        if (preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid ' . $label . ' code.');
        }

        return $value;
    }
}

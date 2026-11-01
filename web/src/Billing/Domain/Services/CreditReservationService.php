<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Public reservation facade with idempotent admission and durable replay.
 */
final class CreditReservationService
{
    public const EXPIRY_RELEASE = 'release';
    public const EXPIRY_SETTLE_ESTIMATE = 'settle_estimate';

    private CreditReservationRuntime $runtime;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BillingService $billing,
        ?LoggerInterface $logger = null,
    ) {
        $this->runtime = new CreditReservationRuntime(
            new CreditReservationInfrastructure(
                $entityManager,
                $billing,
                $logger,
            ),
        );
    }

    public function isBillable(
        WorkspaceEntity $workspace,
        Model $model,
    ): bool {
        return $this->billing->isBillable($workspace, $model);
    }

    /** Extend an existing mission hold without resurrecting expired or settled credit. */
    public function renewMission(string $reservation, WorkspaceEntity $workspace, DateTimeImmutable $until): bool
    {
        $codec = new CreditReservationUuidCodec();
        $db = $this->entityManager->getConnection();
        $db->executeStatement(
            "UPDATE credit_reservation SET expires_at = CASE WHEN expires_at < ? THEN ? ELSE expires_at END WHERE id = ? AND workspace_id = ? AND operation = 'agent_mission' AND status IN ('reserved', 'executing') AND expires_at > ?",
            [$until->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s'), $codec->bytes($reservation), $codec->bytes((string) $workspace->getId()), (new DateTimeImmutable())->format('Y-m-d H:i:s')],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::STRING]
        );
        return (bool) $db->fetchOne("SELECT 1 FROM credit_reservation WHERE id = ? AND workspace_id = ? AND operation = 'agent_mission' AND status IN ('reserved', 'executing') AND expires_at > ?",
            [$codec->bytes($reservation), $codec->bytes((string) $workspace->getId()), (new DateTimeImmutable())->format('Y-m-d H:i:s')],
            [\Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::STRING]);
    }

    /**
     * Backwards-compatible string API for existing generation callers.
     */
    public function reserve(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
        string $operation,
        string $correlationId,
    ): ?string {
        return $this->reserveHandle(
            $workspace,
            $estimate,
            $model,
            $operation,
            $correlationId,
        )?->reservationId;
    }

    public function reserveHandle(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
        string $operation,
        string $correlationId,
        string $expiryPolicy = self::EXPIRY_RELEASE,
        ?DateTimeImmutable $expiresAt = null,
        ?string $requestFingerprint = null,
    ): ?CreditReservationHandle {
        if (
            $estimate->value === null
            || (float) $estimate->value <= 0
        ) {
            return null;
        }
        if (!$this->billing->isBillable($workspace, $model)) {
            return null;
        }

        return $this->admit(
            $workspace,
            $estimate,
            $model,
            $operation,
            $correlationId,
            $expiryPolicy,
            $expiresAt,
            $requestFingerprint,
        );
    }

    /**
     * Persists a zero-cost ledger for BYOK and non-billable operations.
     */
    public function reserveLedgerHandle(
        WorkspaceEntity $workspace,
        Model $model,
        string $operation,
        string $correlationId,
        string $expiryPolicy = self::EXPIRY_RELEASE,
        ?DateTimeImmutable $expiresAt = null,
        ?string $requestFingerprint = null,
    ): CreditReservationHandle {
        return $this->admit(
            $workspace,
            new CreditCount(0),
            $model,
            $operation,
            $correlationId,
            $expiryPolicy,
            $expiresAt,
            $requestFingerprint,
        );
    }

    public function claimProviderCall(
        string|CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): bool {
        return $this->runtime->claim($reservation, $workspace);
    }

    /**
     * @param null|array<string,mixed> $result
     * @throws \JsonException
     */
    public function storeProviderResult(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        ?array $result,
    ): void {
        $this->runtime->store($reservation, $workspace, $result);
    }

    /**
     * @return null|array<string,mixed>
     * @throws \JsonException
     */
    public function providerResult(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?array {
        return $this->runtime->result($reservation, $workspace);
    }

    public function status(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?string {
        return $this->runtime->status($reservation, $workspace);
    }

    public function settle(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        CreditCount $actual,
        Model $model,
    ): void {
        $this->runtime->settle(
            $reservation,
            $workspace,
            $actual,
            $model,
        );
    }

    public function release(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): void {
        $this->runtime->release($reservation, $workspace);
    }

    /** Return the debit actually committed, including a replay after a lost response. */
    public function settleMissionReservation(string $reservation, WorkspaceEntity $workspace, string $missionReference, CreditCount $requested, Model $model): float
    {
        $db = $this->entityManager->getConnection();
        return $db->transactional(function () use ($db, $reservation, $workspace, $missionReference, $requested, $model): float {
            $codec = new CreditReservationUuidCodec();
            $parameters = [$codec->bytes($reservation), $codec->bytes((string) $workspace->getId())];
            $types = [\Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::BINARY];
            $lock = $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform ? '' : ' FOR UPDATE';
            $row = $db->fetchAssociative('SELECT status, operation, correlation_id, model, estimated_credit_count, actual_credit_count, expires_at FROM credit_reservation WHERE id = ? AND workspace_id = ?' . $lock, $parameters, $types);
            if (!$row || $row['operation'] !== 'agent_mission' || $row['model'] !== $model->value || !str_starts_with($row['correlation_id'], $missionReference . ':')) {
                throw new InvalidArgumentException('Mission reservation scope mismatch.');
            }
            if ($row['status'] === 'settled') {
                if (!is_numeric($row['actual_credit_count']) || !is_finite((float) $row['actual_credit_count']) || $row['actual_credit_count'] < 0) { throw new \RuntimeException('Missing settlement evidence.'); }
                return (float) $row['actual_credit_count'];
            }
            if (in_array($row['status'], ['released', 'expired'], true)) { return 0.0; }
            if (!in_array($row['status'], ['reserved', 'executing'], true)) { throw new \RuntimeException('Reservation requires reconciliation.'); }
            if ($row['expires_at'] !== null && new DateTimeImmutable($row['expires_at'], new \DateTimeZone('UTC')) <= new DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
                // An expired mission hold cannot silently become a new customer debit.
                $this->release($reservation, $workspace);
                return 0.0;
            }
            $amount = $requested->value;
            if ($amount === null || !is_finite((float) $amount) || $amount < 0 || $amount > $row['estimated_credit_count']) { throw new InvalidArgumentException('Invalid mission settlement amount.'); }
            $this->settle($reservation, $workspace, $requested, $model);
            $actual = $db->fetchOne('SELECT actual_credit_count FROM credit_reservation WHERE id = ? AND workspace_id = ? AND status = \'settled\'', $parameters, $types);
            if (!is_numeric($actual)) { throw new \RuntimeException('Settlement requires reconciliation.'); }
            return (float) $actual;
        });
    }

    public function expire(
        string|CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): void {
        $this->runtime->expire($reservation, $workspace);
    }

    private function admit(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
        string $operation,
        string $correlationId,
        string $expiryPolicy,
        ?DateTimeImmutable $expiresAt,
        ?string $requestFingerprint,
    ): CreditReservationHandle {
        $this->assertPolicy($expiryPolicy);
        $operation = trim($operation);
        $correlationId = trim($correlationId);
        if ($operation === '' || $correlationId === '') {
            throw new InvalidArgumentException(
                'A reservation operation and correlation id are required.',
            );
        }

        $fingerprint = $requestFingerprint ?? hash(
            'sha256',
            $model->value . ':' . (string) $estimate->value,
        );
        $fingerprint = strtolower(trim($fingerprint));
        if (preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) !== 1) {
            throw new InvalidArgumentException(
                'A SHA-256 reservation request fingerprint is required.',
            );
        }

        return $this->runtime->admit(
            $workspace,
            $estimate,
            $model,
            $operation,
            $correlationId,
            $expiryPolicy,
            $fingerprint,
            $expiresAt,
        );
    }

    private function assertPolicy(string $expiryPolicy): void
    {
        if (
            !in_array(
                $expiryPolicy,
                [
                    self::EXPIRY_RELEASE,
                    self::EXPIRY_SETTLE_ESTIMATE,
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException(
                'Unknown credit reservation expiry policy.',
            );
        }
    }
}

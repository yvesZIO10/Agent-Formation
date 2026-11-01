<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Internal composition root for reservation admission, replay and settlement.
 */
final class CreditReservationRuntime
{
    private CreditReservationUuidCodec $uuids;
    private CreditReservationAdmissionService $admissions;
    private CreditReservationResultStore $results;
    private CreditReservationSettlementService $settlements;

    public function __construct(
        CreditReservationInfrastructure $infrastructure,
    ) {
        $this->uuids = new CreditReservationUuidCodec();
        $this->admissions = new CreditReservationAdmissionService(
            $infrastructure,
            $this->uuids,
        );
        $this->results = new CreditReservationResultStore(
            $infrastructure->entityManager,
            $this->uuids,
        );
        $this->settlements = new CreditReservationSettlementService(
            $infrastructure,
            $this->uuids,
        );
    }

    public function admit(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
        string $operation,
        string $correlationId,
        string $expiryPolicy,
        string $fingerprint,
        ?DateTimeImmutable $expiresAt,
    ): CreditReservationHandle {
        $identifier = $this->uuids->create();
        $createdAt = new DateTimeImmutable();

        return $this->admissions->admit(
            new CreditReservationRequest(
                $workspace,
                $estimate,
                $model,
                $operation,
                $correlationId,
                $expiryPolicy,
                $fingerprint,
                new CreditReservationTiming(
                    $createdAt,
                    $expiresAt ?? $createdAt->modify('+1 hour'),
                ),
                $identifier,
            ),
        );
    }

    public function claim(
        string|CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): bool {
        return $this->results->claim($reservation, $workspace);
    }

    /**
     * @param null|array<string,mixed> $result
     */
    public function store(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        ?array $result,
    ): void {
        if ($result === null) {
            $this->results->clear($reservation, $workspace);
            return;
        }

        $this->results->store($reservation, $workspace, $result);
    }

    /**
     * @return null|array<string,mixed>
     */
    public function result(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?array {
        return $this->results->result($reservation, $workspace);
    }

    public function status(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): ?string {
        return $this->results->status($reservation, $workspace);
    }

    public function settle(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        CreditCount $actual,
        Model $model,
    ): void {
        $this->settlements->settle(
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
        $this->settlements->release($reservation, $workspace);
    }

    public function expire(
        string|CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): void {
        $this->settlements->expire($reservation, $workspace);
    }
}

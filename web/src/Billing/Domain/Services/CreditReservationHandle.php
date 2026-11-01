<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;

/**
 * Immutable reference to one durable credit reservation.
 *
 * The status and creation flag let idempotent callers distinguish a newly
 * admitted operation from a replay without making another provider call.
 */
final readonly class CreditReservationHandle
{
    public string $reservationId;
    public CreditCount $estimate;
    public Model $model;
    public string $operation;
    public string $correlationId;
    public string $expiryPolicy;
    public string $requestFingerprint;
    public string $status;
    public bool $created;
    public ?DateTimeImmutable $expiresAt;

    public function __construct(
        string $reservationId,
        CreditCount $estimate,
        Model $model,
        string $operation,
        string $correlationId,
        string $expiryPolicy,
        string $requestFingerprint,
        CreditReservationHandleState $state,
    ) {
        $this->reservationId = $reservationId;
        $this->estimate = $estimate;
        $this->model = $model;
        $this->operation = $operation;
        $this->correlationId = $correlationId;
        $this->expiryPolicy = $expiryPolicy;
        $this->requestFingerprint = $requestFingerprint;
        $this->status = $state->status;
        $this->created = $state->isCreated();
        $this->expiresAt = $state->expiresAt;
    }

    public function isReserved(): bool
    {
        return $this->status === 'reserved';
    }

    public function isReplay(): bool
    {
        return !$this->created;
    }

    public function isTerminal(): bool
    {
        return in_array(
            $this->status,
            ['settled', 'released'],
            true,
        );
    }

    public function __toString(): string
    {
        return $this->reservationId;
    }
}

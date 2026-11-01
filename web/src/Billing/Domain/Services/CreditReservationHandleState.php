<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use DateTimeImmutable;

final readonly class CreditReservationHandleState
{
    public const CREATED = 'created';
    public const REPLAYED = 'replayed';

    public function __construct(
        public string $status = 'reserved',
        public string $origin = self::CREATED,
        public ?DateTimeImmutable $expiresAt = null,
    ) {
    }

    public function isCreated(): bool
    {
        return $this->origin === self::CREATED;
    }
}

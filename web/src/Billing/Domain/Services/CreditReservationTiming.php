<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use DateTimeImmutable;

final readonly class CreditReservationTiming
{
    public function __construct(
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
    ) {
    }

    public function replayExpiry(mixed $value): ?DateTimeImmutable
    {
        return $value === null
            ? null
            : new DateTimeImmutable((string) $value);
    }
}

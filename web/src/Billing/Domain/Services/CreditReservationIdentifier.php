<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

final readonly class CreditReservationIdentifier
{
    public function __construct(
        public string $value,
        public string $bytes,
    ) {
    }
}

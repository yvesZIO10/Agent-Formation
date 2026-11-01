<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use JsonSerializable;

class TaxLine implements JsonSerializable
{
    public function __construct(
        public readonly string $name,
        public readonly float $rate,
        public readonly TaxAmount $amount,
        public readonly string $kind = 'percent',
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'kind' => $this->kind,
            'rate' => $this->rate,
            'amount' => $this->amount->value,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tax;

use Billing\Domain\ValueObjects\TaxAmount;
use Billing\Domain\ValueObjects\TaxLine;

class TaxResult
{
    /** @var list<TaxLine> */
    public readonly array $lines;

    public function __construct(TaxLine ...$lines)
    {
        $this->lines = array_values($lines);
    }

    public function getTaxTotal(): TaxAmount
    {
        $sum = array_reduce(
            $this->lines,
            fn(int $carry, TaxLine $line) => $carry + $line->amount->value,
            0
        );

        return new TaxAmount($sum);
    }
}

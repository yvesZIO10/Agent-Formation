<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Currency;

use Billing\Domain\ValueObjects\Price;
use Shared\Domain\ValueObjects\CurrencyCode;

interface ExchangeInterface
{
    /**
     * @template T of Price
     * @param T $amount
     * @return T
     */
    public function convert(
        Price $amount,
        CurrencyCode|string $from,
        CurrencyCode|string $to
    ): Price;
}

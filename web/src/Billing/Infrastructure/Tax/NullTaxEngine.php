<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tax;

use Billing\Domain\Entities\OrderEntity;
use Shared\Infrastructure\Atributes\BuiltInAspect;

#[BuiltInAspect]
class NullTaxEngine implements TaxEngineInterface
{
    public const LOOKUP_KEY = 'none';

    public function getLookupKey(): string
    {
        return self::LOOKUP_KEY;
    }

    public function getName(): string
    {
        return 'No tax';
    }

    public function calculate(OrderEntity $order): TaxResult
    {
        return new TaxResult();
    }
}

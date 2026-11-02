<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tax;

use Billing\Domain\Entities\OrderEntity;

interface TaxEngineInterface
{
    public function getLookupKey(): string;

    public function getName(): string;

    public function calculate(OrderEntity $order): TaxResult;
}

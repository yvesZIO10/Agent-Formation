<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

class CoachConfig implements JsonSerializable
{
    /**
     * @param bool $isEnabled Whether the Coach module is available on this plan
     * @param null|float $monthlyCostCap Maximum AI cost in USD per workspace per month (null = unlimited)
     */
    public function __construct(
        public readonly bool $isEnabled = true,
        public readonly ?float $monthlyCostCap = null,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'is_enabled'       => $this->isEnabled,
            'monthly_cost_cap' => $this->monthlyCostCap,
        ];
    }
}

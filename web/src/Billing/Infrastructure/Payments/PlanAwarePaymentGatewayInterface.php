<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Domain\Entities\AbstractPlanSuperclass;

interface PlanAwarePaymentGatewayInterface
{
    /**
     * Returns whether the payment gateway can be used for the given plan.
     *
     * @param AbstractPlanSuperclass $plan The plan or immutable order snapshot.
     *
     * @return bool Whether the payment gateway can be used for the given plan.
     */
    public function supportsPlan(AbstractPlanSuperclass $plan): bool;
}

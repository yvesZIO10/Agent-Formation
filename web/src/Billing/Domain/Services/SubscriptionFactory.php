<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;

final class SubscriptionFactory
{
    public function createFromOrder(
        OrderEntity $order,
    ): SubscriptionEntity {
        $subscription = new SubscriptionEntity(
            $order->getWorkspace(),
            $order->getPlan(),
            $order->getTrialPeriodDays(),
        );
        $subscription->associateOrder($order);

        return $subscription;
    }
}

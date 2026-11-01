<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\AlreadyFulfilledException;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\ValueObjects\OrderStatus;
use Easy\Container\Attributes\Inject;
use Workspace\Domain\Entities\WorkspaceEntity;

class OrderFulfillmentService
{
    private SubscriptionFactory $subscriptions;

    public function __construct(
        #[Inject('option.billing.trial_without_payment')]
        private ?bool $trialWithoutPayment = null,
        ?SubscriptionFactory $subscriptions = null,
    ) {
        $this->subscriptions = $subscriptions
            ?? new SubscriptionFactory();
    }

    public function fulfill(OrderEntity $order): SubscriptionEntity|WorkspaceEntity
    {
        if ($order->isFulfilled()) {
            throw new AlreadyFulfilledException($order);
        }

        if (!$order->isPaid()) {
            throw new InvalidOrderStateException(
                $order,
                OrderStatus::COMPLETED
            );
        }

        $plan = $order->getPlan();
        $workspace = $order->getWorkspace();

        if ($plan->getBillingCycle()->isRenewable()) {
            $subs = $this->subscriptions->createFromOrder($order);
            $workspace->subscribe($subs);
            $order->fulfill();

            if (
                $this->trialWithoutPayment
                && $order->getTrialPeriodDays()->value > 0
            ) {
                $subs->cancel();
            }

            return $subs;
        }

        $workspace->addCredits($plan->getCreditCount());
        $order->fulfill();

        return $workspace;
    }
}

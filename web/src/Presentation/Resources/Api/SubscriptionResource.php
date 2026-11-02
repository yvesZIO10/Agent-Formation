<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Billing\Domain\Entities\SubscriptionEntity;
use JsonSerializable;
use Presentation\Resources\CurrencyResource;
use Presentation\Resources\DateTimeResource;

class SubscriptionResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private SubscriptionEntity $subscription
    ) {
    }

    public function jsonSerialize(): array
    {
        $sub = $this->subscription;

        $output = [
            'id' => $sub->getId(),
            'trial_period_days' => $sub->getTrialPeriodDays(),
            'created_at' => new DateTimeResource($sub->getCreatedAt()),
            'updated_at' => new DateTimeResource($sub->getUpdatedAt()),
            'canceled_at' => new DateTimeResource($sub->getCanceledAt()),
            'cancel_at' => new DateTimeResource($sub->getCancelAt()),
            'renew_at' => new DateTimeResource($sub->getRenewAt()),
            'paid_until' => new DateTimeResource($sub->getPaidUntil()),
            'is_entitled' => $sub->isEntitled(),
            'auto_renews' => $sub->getPaymentAuthorization() !== null,
            'next_billing_at' => new DateTimeResource($sub->getNextBillingAt()),
            'plan' => new PlanSnapshotResource($sub->getPlan()),
            'currency' => $sub->getOrder() ?  new CurrencyResource($sub->getOrder()->getCurrencyCode()) : null,
            'payment_gateway' => $sub->getPaymentGateway(),
            'external_id' => $sub->getExternalId(),
            'status' => $sub->getStatus()->value,
        ];

        return $output;
    }
}

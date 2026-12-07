<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Billing\Domain\Entities\OrderEntity;
use JsonSerializable;
use Presentation\Resources\CurrencyResource;
use Presentation\Resources\DateTimeResource;

class OrderResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(private OrderEntity $order)
    {
    }

    public function jsonSerialize(): array
    {
        $o = $this->order;
        $coupon = $o->getCoupon();

        return [
            'id' => $o->getId(),
            'currency' => new CurrencyResource($o->getCurrencyCode()),
            'status' => $o->getStatus(),
            'trial_period_days' => $o->getTrialPeriodDays(),
            'created_at' => new DateTimeResource($o->getCreatedAt()),
            'updated_at' => new DateTimeResource($o->getUpdatedAt()),
            'coupon' => $coupon ? new CouponResource($coupon) : null,
            'plan' => new PlanSnapshotResource($o->getPlan()),
            'kind' => $o->getKind(),
            'creator_seats' => $o->getCreatorSeats(),
            'learner_seats' => $o->getLearnerSeats(),
            'credits' => $o->getCredits(),
            'subtotal' => $o->getSubtotal(),
            'discount' => $o->getDiscount(),
            'tax' => $o->getTaxAmount(),
            'tax_lines' => $o->getTaxLines(),
            'total' => $o->getTotalPrice(),
            'payment_gateway' => $o->getPaymentGateway(),
        ];
    }
}

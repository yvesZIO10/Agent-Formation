<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Billing\Domain\Entities\PlanEntity;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;

class PlanResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private PlanEntity $plan
    ) {
    }

    public function jsonSerialize(): array
    {
        $plan = $this->plan;

        $output = [
            'id' => $plan->getId(),
            'title' => $plan->getTitle(),
            'description' => $plan->getDescription(),
            'icon' => $plan->getIcon(),
            'price' => $plan->getPrice(),
            'sale_price' => $plan->getSalePrice(),
            'learner_seat_price' => $plan->getLearnerSeatPrice(),
            'creator_credits' => $plan->getCreatorCredits(),
            'learner_credits' => $plan->getLearnerCredits(),
            'billing_cycle' => $plan->getBillingCycle(),


            'member_cap' => $plan->getMemberCap(),
            'creator_cap' => $plan->getCreatorCap(),
            'storage_cap_bytes' => $plan->getStorageCapBytes(),
            'tier' => $plan->getTier(),
            'feature_flags' => \Billing\Application\Services\PlanEntitlements::resolve(
                $plan->getTier(),
                $plan->getFeatureFlags(),
            ),
            'created_at' => new DateTimeResource($plan->getCreatedAt()),
            'updated_at' => new DateTimeResource($plan->getUpdatedAt()),
            'is_featured' => $plan->getIsFeatured(),
            'superiority' => $plan->getSuperiority(),
            'snapshot' => new PlanSnapshotResource($plan->getSnapshot()),
            'coupon' => $plan->getCoupon()
                ? new CouponResource($plan->getCoupon()) : null,
            'discount' => $plan->getDiscount()
                ? $plan->getDiscount()->value : null,
        ];

        $list = $plan->getFeatureList()->value;
        array_walk(
            $list,
            fn(&$item) => $item = $item[0] == '-'
                ? [
                    'title' => trim(substr($item, 1)),
                    'is_included' => false
                ]
                : [
                    'title' => $item,
                    'is_included' => true
                ]
        );

        $output['feature_list'] = $list;

        return $output;
    }
}

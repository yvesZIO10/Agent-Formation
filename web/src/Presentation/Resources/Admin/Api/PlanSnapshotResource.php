<?php

declare(strict_types=1);

namespace Presentation\Resources\Admin\Api;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanSnapshotEntity;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;

class PlanSnapshotResource implements JsonSerializable
{
    public function __construct(
        private PlanSnapshotEntity $plan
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
            'learner_seat_price' => $plan->getLearnerSeatPrice(),
            'creator_credits' => $plan->getCreatorCredits(),
            'learner_credits' => $plan->getLearnerCredits(),
            'billing_cycle' => $plan->getBillingCycle(),
            'tier' => $plan->getTier(),
            'feature_flags' => $plan->getFeatureFlags(),
            'resolved_features' => PlanEntitlements::resolve($plan->getTier(), $plan->getFeatureFlags()),
            'member_cap' => $plan->getMemberCap(),
            'storage_cap_bytes' => $plan->getStorageCapBytes(),
            'created_at' => new DateTimeResource($plan->getCreatedAt()),
            'updated_at' => new DateTimeResource($plan->getUpdatedAt()),
            'plan' => $plan->getPlan() ? new PlanResource($plan->getPlan()) : null,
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

<?php

declare(strict_types=1);

namespace Presentation\Resources\Admin\Api;

use JsonSerializable;
use Billing\Domain\Entities\PlanEntity;
use Presentation\Resources\DateTimeResource;

class PlanResource implements JsonSerializable
{
    /**
     * @param PlanEntity $plan
     * @return void
     */
    public function __construct(
        private PlanEntity $plan
    ) {
    }

    /** @return array  */
    public function jsonSerialize(): array
    {
        $p = $this->plan;

        return [
            'id' => $p->getId(),
            'title' => $p->getTitle(),
            'description' => $p->getDescription(),
            'icon' => $p->getIcon()->value,
            'features' => implode(', ', $p->getFeatureList()->value),
            'price' => $p->getPrice(),
            'learner_seat_price' => $p->getLearnerSeatPrice(),
            'creator_credits' => $p->getCreatorCredits(),
            'learner_credits' => $p->getLearnerCredits(),
            'billing_cycle' => $p->getBillingCycle(),
            'member_cap' => $p->getMemberCap(),
            'creator_cap' => $p->getCreatorCap(),
            'storage_cap_bytes' => $p->getStorageCapBytes(),
            'tier' => $p->getTier(),
            'feature_flags' => $p->getFeatureFlags(),
            'config' => $p->getResolvedConfig()->toArray(),
            'raw_config' => $p->getRawConfig(),
            'resolved_features' => $p->getResolvedConfig()->allFeatures(),
            'superiority' => $p->getSuperiority(),
            'status' => $p->getStatus(),
            'is_featured' => $p->getIsFeatured()->value,
            'created_at' => new DateTimeResource($p->getCreatedAt()),
            'updated_at' => new DateTimeResource($p->getUpdatedAt()),
        ];
    }
}

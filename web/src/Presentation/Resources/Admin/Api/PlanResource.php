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
            'extra_minute_price' => $p->getExtraMinutePrice(),
            'creator_credits' => $p->getCreatorCredits(),
            'learner_credits' => $p->getLearnerCredits(),
            'billing_cycle' => $p->getBillingCycle(),
            'member_cap' => $p->getMemberCap(),
            'storage_cap_bytes' => $p->getStorageCapBytes(),
            'video_minutes_cap' => $p->getVideoMinutesCap(),
            'superiority' => $p->getSuperiority(),
            'status' => $p->getStatus(),
            'is_featured' => $p->getIsFeatured()->value,
            'created_at' => new DateTimeResource($p->getCreatedAt()),
            'updated_at' => new DateTimeResource($p->getUpdatedAt()),
        ];
    }
}

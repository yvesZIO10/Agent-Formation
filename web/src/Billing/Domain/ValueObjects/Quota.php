<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use Billing\Domain\Entities\SubscriptionEntity;

/** What a plan limits. The value is the column of workspace_usage that counts it. */
enum Quota: string
{
    /** People in the workspace, owner excluded. */
    case MEMBERS = 'members';
    case STORAGE_BYTES = 'storage_bytes';
    /** Counted in seconds, capped in minutes, per 30-day window. */
    case VIDEO_SECONDS = 'video_seconds';

    /**
     * In the unit of the counter. Null: unlimited. Storage and minutes come
     * with each Creator seat bought, pooled for the company; a subscription
     * not bought by the seat has those of the plan once.
     */
    public function capOf(SubscriptionEntity $subscription): ?int
    {
        $plan = $subscription->getPlan();
        $seats = $subscription->seatsOf(true) ?? 1;

        return match ($this) {
            self::MEMBERS => $plan->getMemberCap()->value,
            self::STORAGE_BYTES => $plan->getStorageCapBytes() === null ? null : $plan->getStorageCapBytes() * $seats,
            self::VIDEO_SECONDS => $plan->getVideoMinutesCap() === null ? null : $plan->getVideoMinutesCap() * 60 * $seats,
        };
    }
}

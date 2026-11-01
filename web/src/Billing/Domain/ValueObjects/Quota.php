<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use Billing\Domain\Entities\AbstractPlanSuperclass;

/** What a plan limits. The value is the column of workspace_usage that counts it. */
enum Quota: string
{
    /** People in the workspace, owner excluded. */
    case MEMBERS = 'members';
    case STORAGE_BYTES = 'storage_bytes';
    /** Counted in seconds, capped in minutes, per 30-day window. */
    case VIDEO_SECONDS = 'video_seconds';

    /** In the unit of the counter. Null: unlimited. */
    public function capOf(AbstractPlanSuperclass $plan): ?int
    {
        return match ($this) {
            self::MEMBERS => $plan->getMemberCap()->value,
            self::STORAGE_BYTES => $plan->getStorageCapBytes(),
            self::VIDEO_SECONDS => $plan->getVideoMinutesCap() === null ? null : $plan->getVideoMinutesCap() * 60,
        };
    }
}

<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Billing\Application\Services\SubscriptionRenewalService;
use Cron\Domain\Events\CronEvent;

/** Charges what is due. The rights do not wait for it: see SubscriptionEntity::isEntitled(). */
class RenewSubscriptions
{
    public function __construct(private SubscriptionRenewalService $renewals)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->renewals->run();
    }
}

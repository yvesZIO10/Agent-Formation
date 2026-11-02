<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Shared\Infrastructure\Security\PersistentRateLimiter;

final class PruneSecurityRateLimits
{
    public function __construct(private PersistentRateLimiter $limiter)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->limiter->prune();
    }
}

<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Agent\Application\WorkstationSupervision;
use Cron\Domain\Events\CronEvent;

/**
 * Scheduled supervision check (Lot 9, PR 1): flags offline workstations that have
 * queued requests waiting > 15 min, or workstations with 3 consecutive failed runs.
 */
class CheckWorkstationHealth
{
    public function __construct(private WorkstationSupervision $supervision)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->supervision->checkAlerts();
    }
}

<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Learning\Application\WebinarFunnel;

/**
 * Scheduled delivery of webinar funnel reminders (J-1, H-1, starting now, and replay) (Lot 10, PR 2).
 */
class SendWebinarReminders
{
    public function __construct(private WebinarFunnel $funnel)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->funnel->sendDueReminders();
    }
}

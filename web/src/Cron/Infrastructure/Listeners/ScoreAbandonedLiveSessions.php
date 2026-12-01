<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Learning\Application\WebinarLiveSessions;

/**
 * Periodically scores & summarizes live webinar, demo, and onboarding attendees
 * who disconnected without an explicit `conclude_webinar` call (Chantier 6).
 */
class ScoreAbandonedLiveSessions
{
    public function __construct(private WebinarLiveSessions $live)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->live->scoreAbandonedSessions(15, 20);
    }
}

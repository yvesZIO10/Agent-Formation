<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Conversation\Application\VideoVisionJobs;
use Cron\Domain\Events\CronEvent;

/**
 * Advances queued and long-running persistent video vision jobs (`background: true` on Astra 6.3).
 */
class PollVideoVisionJobs
{
    public function __construct(
        private VideoVisionJobs $jobs,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->jobs->pollActiveJobs();
    }
}

<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Agent\Application\MediaJobs;
use Cron\Domain\Events\CronEvent;

/** Every minute: the videos that will not come give their quota back, and the thread says why. */
final class RetireMedia
{
    public function __construct(private MediaJobs $jobs)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->jobs->retire();
    }
}

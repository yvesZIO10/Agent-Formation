<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Agent\Application\ScenarioPreviews;
use Cron\Domain\Events\CronEvent;

/** The previews a request left behind, after ScenarioPreviews::IDLE_DAYS. */
final class ErasePreviews
{
    public function __construct(private ScenarioPreviews $previews)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->previews->eraseIdle();
    }
}

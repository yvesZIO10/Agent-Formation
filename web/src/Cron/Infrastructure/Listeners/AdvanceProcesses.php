<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Services\ProcessRuns;

/**
 * Each minute, the processes under way move on (trou n°13): a task done, an Agent finished,
 * the client's answer or a wait over opens the next blocks.
 */
final class AdvanceProcesses
{
    public function __construct(
        private MissionStore $store,
        private ProcessRuns $runs,
    ) {
    }

    public function __invoke(): void
    {
        foreach ($this->store->due(ProcessRuns::KIND, 100) as $run) {
            try {
                $this->runs->advance($run);
            } catch (\Throwable $error) {
                // One run's trouble must never stop the others, nor the cron's other work.
                error_log('process run ' . $run['id'] . ': ' . $error->getMessage());
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Infrastructure\Privacy\PrivacyErasureStore;

final class ProcessPrivacyErasureRequests
{
    public function __construct(
        private PrivacyErasureOrchestratorInterface $orchestrator,
        private PrivacyErasureStore $store,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        if (!$this->store->isReady()) {
            return;
        }

        $this->orchestrator->processPending(10);
    }
}

<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Learning\Application\XapiConnector;

/**
 * Scheduled delivery of queued xAPI 1.0.3 statements to external LRS endpoints (Lot 9, PR 3).
 */
class DispatchXapiStatements
{
    public function __construct(private XapiConnector $xapi)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->xapi->flushOutbox();
    }
}

<?php

declare(strict_types=1);

namespace Cron\Domain\Events;

use Ai\Infrastructure\Listeners\BackfillMessageParts;
use Ai\Infrastructure\Listeners\PurgeExpiredLibraryItems;
use Cron\Infrastructure\Listeners\AdvanceProcesses;
use Cron\Infrastructure\Listeners\CalculateMRR;
use Cron\Infrastructure\Listeners\CheckProviderBalances;
use Cron\Infrastructure\Listeners\CheckFolderBudgets;
use Cron\Infrastructure\Listeners\EndCancelledSubscriptions;
use Cron\Infrastructure\Listeners\EndFailedGenerations;
use Cron\Infrastructure\Listeners\PruneCache;
use Cron\Infrastructure\Listeners\PruneSecurityRateLimits;
use Cron\Infrastructure\Listeners\ProcessPrivacyErasureRequests;
use Cron\Infrastructure\Listeners\RenewSubscriptions;
use Cron\Infrastructure\Listeners\ReleaseExpiredCreditReservations;
use Cron\Infrastructure\Listeners\SaveLastRun;
use Cron\Infrastructure\Listeners\SendTaskReminders;
use Cron\Infrastructure\Listeners\SweepLumaTemporaryInputs;
use Watch\Infrastructure\Listeners\ScheduleWatches;
use Watch\Infrastructure\Listeners\ProcessWatchNotifications;
use Watch\Infrastructure\Listeners\PurgeExpiredWatchEvidence;
use Easy\EventDispatcher\Attributes\Listener;
use Easy\EventDispatcher\Priority;
use Mcp\Infrastructure\Listeners\PruneOAuthStates;
use Mcp\Infrastructure\Listeners\RefreshConnectorTools;

#[Listener(RenewSubscriptions::class)]
#[Listener(EndCancelledSubscriptions::class)]
#[Listener(CalculateMRR::class)]
#[Listener(EndFailedGenerations::class)]
#[Listener(PruneCache::class)]
#[Listener(PruneSecurityRateLimits::class)]
#[Listener(ProcessPrivacyErasureRequests::class)]
#[Listener(PurgeExpiredLibraryItems::class)]
#[Listener(BackfillMessageParts::class)]
#[Listener(ReleaseExpiredCreditReservations::class)]
#[Listener(SweepLumaTemporaryInputs::class)]
#[Listener(CheckProviderBalances::class)]
#[Listener(CheckFolderBudgets::class)]
#[Listener(SendTaskReminders::class)]
#[Listener(AdvanceProcesses::class)]
#[Listener(ScheduleWatches::class)]
#[Listener(ProcessWatchNotifications::class)]
#[Listener(PurgeExpiredWatchEvidence::class)]
#[Listener(RefreshConnectorTools::class)]
#[Listener(PruneOAuthStates::class)]
// Record the heartbeat before any worker evaluates scheduler health. A worker
// running after a longer pause must not mark its own recovery as interrupted.
#[Listener(SaveLastRun::class, Priority::HIGH)]
class CronEvent
{
}

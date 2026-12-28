<?php

declare(strict_types=1);

namespace Cron\Domain\Events;

use Ai\Application\ClaudeCatalog;
use Ai\Application\OpenAiCatalog;
use Assistant\Application\KnowledgeIndex;
use Assistant\Application\UnansweredQuestions;
use Billing\Application\Services\LiveVoices;
use Cron\Infrastructure\Listeners\CalculateMRR;
use Cron\Infrastructure\Listeners\ChargeStorage;
use Cron\Infrastructure\Listeners\CheckWorkstationHealth;
use Cron\Infrastructure\Listeners\DispatchXapiStatements;
use Cron\Infrastructure\Listeners\EndCancelledSubscriptions;
use Cron\Infrastructure\Listeners\ErasePreviews;
use Cron\Infrastructure\Listeners\FollowPresentations;
use Cron\Infrastructure\Listeners\PollVideoVisionJobs;
use Cron\Infrastructure\Listeners\PruneCache;
use Cron\Infrastructure\Listeners\PruneSecurityRateLimits;
use Cron\Infrastructure\Listeners\ProcessPrivacyErasureRequests;
use Cron\Infrastructure\Listeners\PurgeOrphanCourseFiles;
use Cron\Infrastructure\Listeners\RemindExpiringSubscriptions;
use Cron\Infrastructure\Listeners\RenewSubscriptions;
use Cron\Infrastructure\Listeners\RetireMedia;
use Cron\Infrastructure\Listeners\SaveLastRun;
use Cron\Infrastructure\Listeners\ScoreAbandonedLiveSessions;
use Cron\Infrastructure\Listeners\SendAlerts;
use Cron\Infrastructure\Listeners\SendWebinarReminders;
use Easy\EventDispatcher\Attributes\Listener;
use Easy\EventDispatcher\Priority;
use Learning\Application\Certificates;
use Learning\Application\Payouts;
use Learning\Application\Reminders;

#[Listener(RenewSubscriptions::class)]
#[Listener(RemindExpiringSubscriptions::class)]
#[Listener(EndCancelledSubscriptions::class)]
#[Listener(CalculateMRR::class)]
#[Listener(PruneCache::class)]
#[Listener(PruneSecurityRateLimits::class)]
#[Listener(ErasePreviews::class)]
#[Listener(PurgeOrphanCourseFiles::class)]
#[Listener(RetireMedia::class)]
#[Listener(ProcessPrivacyErasureRequests::class)]
#[Listener(Reminders::class)]
#[Listener(Certificates::class)]
// The payouts of the market place, at each payout date (lot 6, palier 6, PR 5).
#[Listener(Payouts::class)]
// The index of the assistant of the learners, each minute (lot 7, PR 1).
#[Listener(KnowledgeIndex::class)]
// The questions left unanswered put in their group by Haiku (lot 7, PR 3).
#[Listener(UnansweredQuestions::class)]
// Workstation fleet supervision: offline-with-queue & repeated-failure alerts (Lot 9, PR 1).
#[Listener(CheckWorkstationHealth::class)]
// Outbound xAPI 1.0.3 LRS outbox dispatcher with exponential backoff (Lot 9, PR 3).
#[Listener(DispatchXapiStatements::class)]
// Webinar funnel email reminders (J-1, H-1, live start, replay) (Lot 10, PR 2).
#[Listener(SendWebinarReminders::class)]
// Auto-score live demo, onboarding, and 1-to-N webinar attendees who left without explicit conclude_webinar (Chantier 6).
#[Listener(ScoreAbandonedLiveSessions::class)]
// The live sessions follow the presentation they show, published again since.
#[Listener(FollowPresentations::class)]
// Poll asynchronous and persistent video vision jobs (Astra 6.3 / multi-driver).
#[Listener(PollVideoVisionJobs::class)]
// Each company pays a day of its files, once a day (crédit unifié, PR 3b).
#[Listener(ChargeStorage::class)]
// The live voices whose screen went silent, or past their cap: paid up to now and hung up (audit sécurité du 11/12).
#[Listener(LiveVoices::class)]
// The new Claude models, from Anthropic's own list, four times a day.
#[Listener(ClaudeCatalog::class)]
// The GPT models of the platform's own OpenAI key, as often.
#[Listener(OpenAiCatalog::class)]
// The serious errors, in one e-mail every 15 minutes at most (mise en service pilote, PR 4).
#[Listener(SendAlerts::class)]
// Record the heartbeat before any worker evaluates scheduler health. A worker
// running after a longer pause must not mark its own recovery as interrupted.
#[Listener(SaveLastRun::class, Priority::HIGH)]
class CronEvent
{
}

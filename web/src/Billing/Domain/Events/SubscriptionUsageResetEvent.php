<?php

declare(strict_types=1);

namespace Billing\Domain\Events;

use Affiliate\Application\Listeners\TrackRecurringConversion;
use Easy\EventDispatcher\Attributes\Listener;

#[Listener(TrackRecurringConversion::class)]
class SubscriptionUsageResetEvent extends AbstractSubscriptionEvent {}

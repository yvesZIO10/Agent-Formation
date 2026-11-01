<?php

declare(strict_types=1);

namespace Billing\Domain\Events;

use Easy\EventDispatcher\Attributes\Listener;

class SubscriptionUsageResetEvent extends AbstractSubscriptionEvent {}

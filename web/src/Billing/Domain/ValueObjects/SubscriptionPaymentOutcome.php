<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

/** What the payment provider reported about the last charge of a subscription (C2-30). */
enum SubscriptionPaymentOutcome: string
{
    case PAID = 'paid';
    case FAILED = 'failed';
}

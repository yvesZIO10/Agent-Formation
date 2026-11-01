<?php

declare(strict_types=1);

namespace Billing\Application\Commands;

use Billing\Application\CommandHandlers\RecordSubscriptionPaymentCommandHandler;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\SubscriptionPaymentOutcome;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

/**
 * Records what the payment provider reported about a subscription charge
 * (C2-30). A failed charge suspends the credit renewals of the subscription
 * until a successful charge is reported.
 */
#[Handler(RecordSubscriptionPaymentCommandHandler::class)]
class RecordSubscriptionPaymentCommand
{
    public Id|SubscriptionEntity $subscription;

    public function __construct(
        string|Id|SubscriptionEntity $subscription,
        public readonly SubscriptionPaymentOutcome $outcome,
        /** When the provider issued the report, to ignore late older ones. */
        public readonly ?\DateTimeInterface $reportedAt = null,
    ) {
        $this->subscription = is_string($subscription)
            ? new Id($subscription) : $subscription;
    }
}

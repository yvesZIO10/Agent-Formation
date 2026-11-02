<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\ReadSubscriptionCommand;
use Billing\Application\Commands\RecordSubscriptionPaymentCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Domain\ValueObjects\SubscriptionPaymentOutcome;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * What a provider webhook does to a subscription: records whether a charge
 * was paid (C2-30) or cancels it. Unknown subscriptions are ignored: the
 * provider also notifies subscriptions that were never completed here.
 */
final class SubscriptionWebhookActions
{
    public const PAID = 'paid';
    public const FAILED = 'failed';

    public function __construct(private Dispatcher $dispatcher)
    {
    }

    /**
     * @param mixed $externalId The subscription id as the provider sent it
     * @param self::PAID|self::FAILED $outcome
     */
    public function record(string $gateway, mixed $externalId, string $outcome, ?\DateTimeInterface $reportedAt = null): void
    {
        $sub = $this->find($gateway, $externalId);
        if ($sub !== null) {
            $this->recordFor($sub, $outcome, $reportedAt);
        }
    }

    /** @param self::PAID|self::FAILED $outcome */
    public function recordFor(SubscriptionEntity $sub, string $outcome, ?\DateTimeInterface $reportedAt = null): void
    {
        $this->dispatcher->dispatch(new RecordSubscriptionPaymentCommand($sub, match ($outcome) {
            self::PAID => SubscriptionPaymentOutcome::PAID,
            self::FAILED => SubscriptionPaymentOutcome::FAILED,
        }, $reportedAt));
    }

    /** @param mixed $externalId The subscription id as the provider sent it */
    public function cancel(string $gateway, mixed $externalId): void
    {
        $sub = $this->find($gateway, $externalId);
        if ($sub !== null) {
            $this->cancelFor($sub);
        }
    }

    public function cancelFor(SubscriptionEntity $sub): void
    {
        try {
            $this->dispatcher->dispatch(new CancelSubscriptionCommand($sub));
        } catch (PlanNotFoundException) {
            // Kept from the former handlers: a subscription whose plan is
            // gone has nothing left to cancel on this side.
        }
    }

    /** @return SubscriptionEntity|null The subscription the provider refers to, if it exists here. */
    public function find(string $gateway, mixed $externalId): ?SubscriptionEntity
    {
        if (!is_string($externalId) || $externalId === '') {
            return null;
        }

        try {
            /** @var SubscriptionEntity $sub */
            $sub = $this->dispatcher->dispatch(new ReadSubscriptionCommand($gateway, $externalId));
        } catch (SubscriptionNotFoundException) {
            return null;
        }

        return $sub;
    }
}

<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Domain\Entities\PaymentWebhookEventEntity;
use Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface;

/**
 * Remembers the webhook events already processed (C2-34), so a delivery
 * the provider repeats is acknowledged without being applied again.
 *
 * The record is persisted with the effects of the event, in the same unit
 * of work: a request that fails records nothing, so the provider's retry
 * is applied. Two simultaneous deliveries of one event both pass this
 * check; the second one then fails on the unique key at flush time, its
 * effects are discarded and the provider's retry finds the record.
 */
final class WebhookEventRegistry
{
    public function __construct(private PaymentWebhookEventRepositoryInterface $events)
    {
    }

    /** True the first time the event is seen; it is then recorded. */
    public function isNew(string $gateway, string $eventId): bool
    {
        if ($this->events->has($gateway, $eventId)) {
            return false;
        }

        $this->events->add(new PaymentWebhookEventEntity($gateway, $eventId));

        return true;
    }
}

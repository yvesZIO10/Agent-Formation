<?php

declare(strict_types=1);

namespace Billing\Domain\Repositories;

use Billing\Domain\Entities\PaymentWebhookEventEntity;
use Shared\Domain\Repositories\RepositoryInterface;

interface PaymentWebhookEventRepositoryInterface extends RepositoryInterface
{
    public function has(string $gateway, string $eventId): bool;

    public function add(PaymentWebhookEventEntity $event): static;
}

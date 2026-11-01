<?php

declare(strict_types=1);

namespace Billing\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A payment webhook event already processed (C2-34). The provider may
 * deliver an event several times: the first delivery is recorded here, the
 * next ones are acknowledged without acting again.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment_webhook_event')]
final class PaymentWebhookEventEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $gateway;

    #[ORM\Id]
    // Provider event ids are opaque, case-sensitive identifiers. The MySQL
    // migration pins this column to utf8mb4_bin, as for federated_identity.
    #[ORM\Column(name: 'event_id', type: Types::STRING, length: 255)]
    private string $eventId;

    #[ORM\Column(name: 'received_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $receivedAt;

    public function __construct(string $gateway, string $eventId)
    {
        $this->gateway = $gateway;
        $this->eventId = $eventId;
        $this->receivedAt = new DateTimeImmutable();
    }

    public function getGateway(): string
    {
        return $this->gateway;
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getReceivedAt(): DateTimeImmutable
    {
        return $this->receivedAt;
    }
}

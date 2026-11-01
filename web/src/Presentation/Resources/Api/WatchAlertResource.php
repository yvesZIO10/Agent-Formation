<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Watch\Domain\Entities\WatchAlertEntity;

final class WatchAlertResource implements JsonSerializable
{
    public function __construct(private WatchAlertEntity $alert)
    {
    }
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'object' => 'watch_alert',
            'id' => (string) $this->alert->getId(),
            'watch_id' => (string) $this->alert->getWatch()->getId(),
            'signal' => new WatchSignalResource($this->alert->getSignal()),
            'status' => $this->alert->getStatus()->value,
            'channels' => $this->alert->getChannels(),
            'delivery_state' => $this->alert->getDeliveryState(),
            'dedup_until' => new DateTimeResource($this->alert->getDedupUntil()),
            'delivered_at' => new DateTimeResource($this->alert->getDeliveredAt()),
            'acknowledged_at' => new DateTimeResource($this->alert->getAcknowledgedAt()),
            'created_at' => new DateTimeResource($this->alert->getCreatedAt()),
        ];
    }
}

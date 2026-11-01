<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Watch\Domain\Entities\WatchDigestEntity;

final class WatchDigestResource implements JsonSerializable
{
    public function __construct(private WatchDigestEntity $digest)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'object' => 'watch_digest',
            'id' => (string) $this->digest->getId(),
            'watch_id' => (string) $this->digest->getWatch()->getId(),
            'status' => $this->digest->getStatus()->value,
            'channels' => $this->digest->getChannels(),
            'delivery_state' => $this->digest->getDeliveryState(),
            'window_start' => new DateTimeResource($this->digest->getWindowStart()),
            'window_end' => new DateTimeResource($this->digest->getWindowEnd()),
            'scheduled_at' => new DateTimeResource($this->digest->getScheduledAt()),
            'timezone' => $this->digest->getTimezone(),
            'summary' => $this->digest->getSummary(),
            'signal_ids' => $this->digest->getSignalIds(),
            'checksum' => $this->digest->getChecksum(),
            'delivered_at' => new DateTimeResource($this->digest->getDeliveredAt()),
            'created_at' => new DateTimeResource($this->digest->getCreatedAt()),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Agent\Domain\Entities\WorkstationEntity;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;

class WorkstationResource implements JsonSerializable
{
    public function __construct(
        private WorkstationEntity $workstation,
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->workstation->getId(),
            'name' => $this->workstation->getName(),
            'status' => $this->workstation->getStatus(),
            'last_seen_at' => new DateTimeResource($this->workstation->getLastSeenAt()),
            'revoked_at' => new DateTimeResource($this->workstation->getRevokedAt()),
            'created_at' => new DateTimeResource($this->workstation->getCreatedAt()),
        ];
    }
}

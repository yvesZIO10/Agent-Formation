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
        $owner = $this->workstation->getUser();

        return [
            'id' => $this->workstation->getId(),
            'name' => $this->workstation->getName(),
            // Who paired it: null before the PCs had an owner (they must be paired again).
            'owner' => $owner === null ? null : [
                'id' => $owner->getId(),
                'name' => trim($owner->getFirstName()->value . ' ' . $owner->getLastName()->value),
            ],
            'status' => $this->workstation->getStatus(),
            'last_seen_at' => new DateTimeResource($this->workstation->getLastSeenAt()),
            'revoked_at' => new DateTimeResource($this->workstation->getRevokedAt()),
            'created_at' => new DateTimeResource($this->workstation->getCreatedAt()),
        ];
    }
}

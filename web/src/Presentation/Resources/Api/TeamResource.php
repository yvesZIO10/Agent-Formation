<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Presentation\Resources\DateTimeResource;
use Workspace\Domain\Entities\TeamEntity;

class TeamResource implements JsonSerializable
{
    public function __construct(
        private TeamEntity $team,
    ) {
    }

    public function jsonSerialize(): array
    {
        $members = [];
        foreach ($this->team->getUsers() as $user) {
            $members[] = new UserResource($user);
        }

        return [
            'id' => $this->team->getId(),
            'name' => $this->team->getName(),
            'members' => $members,
            // Who leads it (lot 6, palier 7, PR 4): they follow it and assign to it.
            'leads' => $this->team->getLeadIds(),
            'created_at' => new DateTimeResource($this->team->getCreatedAt()),
            'updated_at' => new DateTimeResource($this->team->getUpdatedAt()),
        ];
    }
}

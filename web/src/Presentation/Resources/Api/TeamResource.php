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
            'created_at' => new DateTimeResource($this->team->getCreatedAt()),
            'updated_at' => new DateTimeResource($this->team->getUpdatedAt()),
        ];
    }
}

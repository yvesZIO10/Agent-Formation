<?php

declare(strict_types=1);

namespace Presentation\Resources\Shell;

use JsonSerializable;
use Presentation\Resources\Api\Traits\TwigResource;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkspaceSelectorResource implements JsonSerializable
{
    use TwigResource;

    public function __construct(private UserEntity $user)
    {
    }

    public function jsonSerialize(): array
    {
        $items = [];
        $owned = [];

        foreach ($this->user->getOwnedWorkspaces() as $workspace) {
            $id = (string) $workspace->getId();
            $owned[$id] = true;
            $items[$id] = $this->item($workspace, 'owner');
        }

        foreach ($this->user->getWorkspaces() as $workspace) {
            $id = (string) $workspace->getId();
            $items[$id] ??= $this->item($workspace, 'member');
        }

        return [
            'data' => array_values($items),
            'owned_count' => count($owned),
        ];
    }

    /** @return array{id:string,name:string,role:string} */
    private function item(WorkspaceEntity $workspace, string $role): array
    {
        return [
            'id' => (string) $workspace->getId(),
            'name' => $workspace->getName()->value,
            'role' => $role,
        ];
    }
}

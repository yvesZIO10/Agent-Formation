<?php

declare(strict_types=1);

namespace Presentation\Resources\Shell;

use JsonSerializable;
use Presentation\Resources\Api\UserResource;
use Presentation\Resources\Api\WorkspaceResource;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class WorkspaceShellResource implements JsonSerializable
{
    public function __construct(private WorkspaceEntity $workspace)
    {
    }

    public function jsonSerialize(): array
    {
        $workspace = (new WorkspaceResource($this->workspace, ['private']))->jsonSerialize();

        return [
            'id' => $workspace['id'],
            'name' => $workspace['name'],
            'owner' => new UserResource($this->workspace->getOwner()),
            'subscription' => $workspace['subscription'],
        ];
    }
}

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
            'team_labels' => $workspace['team_labels'],
            'owner' => new UserResource($this->workspace->getOwner()),
            'credit_count' => $workspace['credit_count'],
            'total_credit_count' => $workspace['total_credit_count'],
            'credit_balance' => $workspace['credit_balance'] ?? null,
            'credit_left_percent' => $workspace['credit_left_percent'] ?? null,
            'subscription' => $workspace['subscription'],
            'usage_session' => $workspace['usage_session'],
        ];
    }
}

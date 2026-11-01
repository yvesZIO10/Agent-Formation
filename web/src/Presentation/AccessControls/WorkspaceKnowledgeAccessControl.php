<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class WorkspaceKnowledgeAccessControl
{
    public function __construct(
        private WorkspaceAccessControl $workspaces,
        private WorkspaceKnowledgePolicyService $policy,
    ) {
    }

    public function getGrantedWorkspace(
        Permission $permission,
        UserEntity $user,
        string|WorkspaceEntity $workspace,
    ): WorkspaceEntity {
        $workspace = $this->workspaces->getGrantedWorkspace($permission, $user, $workspace);
        $reason = $this->policy->workspaceReason($workspace);
        if ($reason !== null) {
            throw new HttpException(
                message: $reason === 'PERSONAL_WORKSPACE_KNOWLEDGE_NOT_AVAILABLE'
                    ? 'SharePoint knowledge is only available in shared workspaces.'
                    : 'SharePoint knowledge isn’t available in this workspace.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: strtolower($reason),
            );
        }

        return $workspace;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|WorkspaceEntity $workspace,
    ): void {
        $this->getGrantedWorkspace($permission, $user, $workspace);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Workspace;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/microsoft', method: RequestMethod::GET)]
final class MicrosoftWorkspaceView extends WorkspaceView implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $access,
        private WorkspaceKnowledgePolicyService $policy,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $this->access->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, $workspace);

        if ($workspace->isPersonal()) {
            return new RedirectResponse('/app/workspace?knowledge=personal-unavailable');
        }

        if ($this->policy->workspaceReason($workspace) !== null) {
            return new RedirectResponse('/app/workspace?knowledge=unavailable#microsoft-365');
        }

        return new ViewResponse('/templates/app/workspace/microsoft-setup.twig');
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\OrganizationRoles;
use Assistant\Application\SopStudio;
use Assistant\Application\WorkspaceKnowledge;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Organization SOP library (`/app/sops`): strictly limited to active workspace members
 * (never external marketplace buyers). Exposes only SOPs authorized by `OrganizationRoles::resolveSopAccess()`.
 */
#[Route(path: '/[uuid:id]/learner/sops', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/learner/sops/[uuid:kid]', method: RequestMethod::GET)]
class LearnerSopsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
        private SopStudio $sop,
        private OrganizationRoles $orgRoles,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));
        $wsRole = $this->ac->roleOf($user, $workspace)?->value;
        if ($wsRole === null) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $kid = $request->getAttribute('kid');

        try {
            if (is_string($kid) && $kid !== '') {
                return new JsonResponse([
                    'data' => $this->knowledge->getLearnerSop($workspace, $kid, $user, $wsRole, $this->orgRoles),
                ]);
            }

            return new JsonResponse(['data' => $this->sop->listAccessibleSops($workspace, $user, $wsRole, learnerPortal: true)]);
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::NOT_FOUND);
        }
    }
}

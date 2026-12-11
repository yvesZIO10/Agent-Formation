<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\SopStudio;
use Assistant\Application\WorkspaceKnowledge;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Organization SOP library (`/app/sops`): exposes every SOP the current member can access
 * (published learner-visible SOPs, SOPs shared via @roles/teams/members/org, and their own drafts).
 */
#[Route(path: '/[uuid:id]/learner/sops', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/learner/sops/[uuid:kid]', method: RequestMethod::GET)]
class LearnerSopsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
        private SopStudio $sop,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));
        // A buyer reaches the learning space, never its SOPs: null, not a learner.
        $wsRole = $this->ac->roleOf($user, $workspace)?->value;
        $kid = $request->getAttribute('kid');

        try {
            if (is_string($kid) && $kid !== '') {
                return new JsonResponse(['data' => $this->knowledge->getLearnerSop($workspace, $kid, $wsRole)]);
            }

            return new JsonResponse(['data' => $this->sop->listAccessibleSops($workspace, $user, $wsRole)]);
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::NOT_FOUND);
        }
    }
}

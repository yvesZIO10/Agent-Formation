<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Assignments;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The assignments of the company (lot 6, palier 4, PR 2), for who builds the
 * courses: the list, a new one, its due date changed, one withdrawn. What a
 * person has to follow is « mine », open to every member.
 */
#[Route(path: '/[uuid:id]/assignments', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/assignments', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/assignments/[uuid:aid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/assignments/[uuid:aid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/assignments/mine', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/assignments/choices', method: RequestMethod::GET)]
class AssignmentsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Assignments $assignments,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        if (str_ends_with($request->getUri()->getPath(), '/assignments/mine')) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));

            return new JsonResponse(['object' => 'list', 'data' => $this->assignments->mine($user, $workspace)], headers: ['Cache-Control' => 'no-store']);
        }

        // Who builds the courses assigns to anyone; a learner marked lead, to their teams and their members (PR 4).
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));
        $teams = $this->ac->followedTeams($user, $workspace);
        $withEmails = $this->ac->canManageWorkspace($user, $workspace);
        if (str_ends_with($request->getUri()->getPath(), '/assignments/choices')) {
            return new JsonResponse(['data' => $this->assignments->choices($workspace, $teams, $withEmails)], headers: ['Cache-Control' => 'no-store']);
        }
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            if ($request->getAttribute('aid') === null) {
                return $method === RequestMethod::GET->value
                    ? new JsonResponse(['object' => 'list', 'data' => $this->assignments->all($teams, $withEmails)])
                    : new JsonResponse(['data' => $this->assignments->create($workspace, $user, $body, $teams, $withEmails)], StatusCode::CREATED);
            }
            $assignment = $this->assignments->find($request->getAttribute('aid'), $workspace);
            if ($assignment === null || !$this->assignments->within($assignment, $teams)) {
                throw new NotFoundException(param: 'aid');
            }
            if ($method === RequestMethod::DELETE->value) {
                $this->assignments->remove($assignment);

                return new EmptyResponse();
            }

            return new JsonResponse(['data' => $this->assignments->edit($assignment, $body, $withEmails)]);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_assignment');
        }
    }
}

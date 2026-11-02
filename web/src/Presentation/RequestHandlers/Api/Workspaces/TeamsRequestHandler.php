<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\TeamResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\Name;

/** Lists and creates the teams of a workspace. */
#[Route(path: '/[uuid:id]/teams', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/teams', method: RequestMethod::POST)]
class TeamsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $isRead = $request->getMethod() === RequestMethod::GET->value;

        $ws = $this->ac->getGrantedWorkspace(
            $isRead ? Permission::TEAM_READ : Permission::WORKSPACE_MANAGE,
            $user,
            $request->getAttribute('id')
        );

        if ($isRead) {
            $list = new ListResource();
            foreach ($ws->getTeams() as $team) {
                $list->pushData(new TeamResource($team));
            }

            return new JsonResponse($list);
        }

        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:50',
        ]);

        /** @var object{name:string} */
        $payload = $request->getParsedBody();
        $name = new Name($payload->name);

        if ($ws->hasTeamNamed($name)) {
            throw new HttpException(
                message: 'A team already has this name.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'name',
                errorCode: 'team_name_taken',
            );
        }

        return new JsonResponse(new TeamResource($ws->addTeam($name)), StatusCode::CREATED);
    }
}

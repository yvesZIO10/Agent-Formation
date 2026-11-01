<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\TeamResource;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\Name;

/** Renames and deletes a team. */
#[Route(path: '/[uuid:id]/teams/[uuid:tid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/teams/[uuid:tid]', method: RequestMethod::DELETE)]
class TeamRequestHandler extends WorkspaceApi implements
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

        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_MANAGE,
            $user,
            $request->getAttribute('id')
        );

        $team = $ws->getTeam(new Id($request->getAttribute('tid')))
            ?? throw new NotFoundException(param: 'tid');

        if ($request->getMethod() === RequestMethod::DELETE->value) {
            $ws->removeTeam($team);

            return new EmptyResponse();
        }

        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:50',
        ]);

        /** @var object{name:string} */
        $payload = $request->getParsedBody();
        $name = new Name($payload->name);

        if ($ws->hasTeamNamed($name, $team)) {
            throw new HttpException(
                message: 'A team already has this name.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'name',
                errorCode: 'team_name_taken',
            );
        }

        $team->rename($name);

        return new JsonResponse(new TeamResource($team));
    }
}

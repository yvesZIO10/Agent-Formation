<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadWorkspaceRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
    ) {
    }

    /**
     * @throws NotFoundException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $user,
            $request->getAttribute('id')
        );

        return new JsonResponse(new WorkspaceResource(
            $ws,
            match (true) {
                $this->ac->canManageWorkspace($user, $ws) => ['private', 'user', 'invitations'],
                $this->ac->roleOf($user, $ws) === WorkspaceMembershipRole::LEARNER => ['private'],
                default => ['private', 'user'],
            }
        ));
    }
}

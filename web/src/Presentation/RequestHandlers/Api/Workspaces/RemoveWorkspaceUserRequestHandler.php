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
use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\DeleteWorkspaceUserCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

#[Route(path: '/[uuid:id]/users/[uuid:uid]', method: RequestMethod::DELETE)]
class RemoveWorkspaceUserRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Dispatcher $dispatcher,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        try {
            $cmd = new DeleteWorkspaceUserCommand(
                $request->getAttribute("id"),
                $request->getAttribute("uid")
            );

            /** @var WorkspaceEntity */
            $ws = $this->dispatcher->dispatch($cmd);
        } catch (WorkspaceNotFoundException | WorkspaceUserNotFoundException $th) {
            throw new NotFoundException(
                previous: $th,
                param: "id"
            );
        }

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $isSelf = $user->getId()->getValue()->toString()
            === $request->getAttribute('uid');
        $this->audit?->recordBestEffort(
            'workspace.membership_remove',
            'success',
            'user',
            (string) $user->getId()->getValue(),
            'membership',
            (string) $request->getAttribute('uid'),
            (string) $ws->getId()->getValue(),
            ['self_service' => $isSelf],
        );

        if ($isSelf) {
            return new EmptyResponse();
        } else {
            return new JsonResponse(new WorkspaceResource(
                $ws,
                ['private', 'user', 'invitations']
            ));
        }
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        if ($user->getId()->getValue()->toString() === $req->getAttribute("uid")) {
            // User leaving workspace
            $this->ac->denyUnlessGranted(
                Permission::WORKSPACE_READ,
                $user,
                $req->getAttribute("id")
            );
            return;
        }

        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_MANAGE,
            $user,
            $req->getAttribute("id")
        );

        $target = $ws->roleOf(new Id($req->getAttribute("uid")));
        $actorRole = $this->ac->roleOf($user, $ws);
        if ($target !== null && ($actorRole === null || !$actorRole->outranks($target))) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }
}

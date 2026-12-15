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
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\OwnedWorkspaceCapException;
use User\Domain\Exceptions\UserNotFoundException;
use Workspace\Application\Commands\UpdateWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkspaceRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var object{name?:string,owner_id?:string} */
        $payload = $request->getParsedBody();

        $id = $request->getAttribute('id');
        $cmd = new UpdateWorkspaceCommand($id);

        if (property_exists($payload, 'name')) {
            $cmd->setName($payload->name);
        }

        if (property_exists($payload, 'address')) {
            $cmd->setAddress(json_decode(json_encode($payload->address), true));
        }

        if (property_exists($payload, 'owner_id')) {
            $cmd->setOwnerId($payload->owner_id);
        }


        try {
            /** @var WorkspaceEntity */
            $ws = $this->dispatcher->dispatch($cmd);
        } catch (WorkspaceNotFoundException | WorkspaceUserNotFoundException | UserNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        } catch (OwnedWorkspaceCapException $th) {
            throw new HttpException(
                message: 'The owned workspace limit has been reached.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'owned_workspace_cap',
            );
        }

        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        if (property_exists($payload, 'owner_id')) {
            $this->audit?->recordBestEffort(
                'workspace.owner_change',
                'success',
                'user',
                (string) $actor->getId()->getValue(),
                'workspace',
                (string) $ws->getId()->getValue(),
                (string) $ws->getId()->getValue(),
            );
        }

        return new JsonResponse(new WorkspaceResource(
            $ws,
            ['private', 'user', 'invitations']
        ));
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $parsed = $req->getParsedBody();
        $this->ac->denyUnlessGranted(
            is_object($parsed) && property_exists($parsed, 'owner_id')
                ? Permission::WORKSPACE_OWNER
                : Permission::WORKSPACE_MANAGE,
            $user,
            $req->getAttribute("id")
        );

        $this->validator->validateRequest($req, [
            'name' => 'string|max:50',
            'owner_id' => 'sometimes|uuid',
            'address' => 'sometimes|array',
        ]);
    }
}

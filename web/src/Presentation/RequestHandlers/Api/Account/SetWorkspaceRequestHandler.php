<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\UserResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\SetCurrentWorkspaceCommand;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

#[Route(path: '/workspace', method: RequestMethod::PUT)]
#[Route(path: '/workspace', method: RequestMethod::POST)]
class SetWorkspaceRequestHandler extends AccountApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private WorkspaceAccessControl $ac,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $this->validateRequest($request);

        /** @var object{id:string} */
        $payload = $request->getParsedBody();

        $this->ac->denyUnlessGranted(Permission::WORKSPACE_READ, $user, $payload->id);

        try {
            $this->dispatcher->dispatch(new SetCurrentWorkspaceCommand(
                $user,
                $payload->id
            ));
        } catch (WorkspaceNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th,
            );
        }

        return new JsonResponse(new UserResource(
            $user,
            ['private', 'preferences']
        ));
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'id' => 'required|uuid',
        ]);
    }
}

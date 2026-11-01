<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Installation;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\UserResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\CreateUserCommand;
use User\Domain\Entities\UserEntity;

#[Route(path: '/users', method: RequestMethod::POST)]
class UsersApi extends InstallationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private Validator $validator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // The first administrator follows the same password rules as every
        // other account (audit C2-03, review of 15/10).
        $this->validator->validateRequest($request, [
            'email' => 'required|email',
            'password' => 'required|string|min:8|max:128'
                . '|regex:/\A[^\x00]*\z/D|different:email|uncommon_password',
        ]);

        $user = $this->createUserAccount($request);

        return new JsonResponse(new UserResource($user, ['private']));
    }

    private function createUserAccount(ServerRequestInterface $request): UserEntity
    {
        $payload = $request->getParsedBody();

        $cmd = new CreateUserCommand(
            $payload->email,
            $payload->first_name,
            $payload->last_name
        );

        $cmd->setPassword($payload->password);
        $cmd->setStatus(1);
        $cmd->setRole(1);

        return $this->dispatcher->dispatch($cmd);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Auth;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\Api\Auth\AuthResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\CreateUserCommand;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Exceptions\EmailTakenException;
use User\Domain\Exceptions\UserNotFoundException;
use Workspace\Application\Commands\ReadInvitationCommand;
use Workspace\Domain\Exceptions\InvitationNotFoundException;

/**
 * The link of an invitation, for someone who may have no account: the token
 * alone tells what it is for, and creates the account of the address it was
 * sent to. Whoever holds the link reads that mailbox, so the address counts
 * as verified. Joining stays a separate POST, the same for everyone.
 */
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/invitation', method: RequestMethod::POST)]
#[Route(path: '/invitation/signup', method: RequestMethod::POST)]
class InvitationRequestHandler extends AuthApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        #[Inject('option.site.user_accounts_enabled')]
        private bool $userAccountsEnabled = true,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['token' => 'required|string|max:128']);

        /** @var object{token:string} */
        $payload = $request->getParsedBody();

        try {
            $invitation = $this->dispatcher->dispatch(new ReadInvitationCommand($payload->token));
        } catch (InvitationNotFoundException $th) {
            throw new NotFoundException(param: 'token', previous: $th);
        }

        if (!str_ends_with($request->getUri()->getPath(), '/signup')) {
            return new JsonResponse($invitation + ['has_account' => $this->hasAccount($invitation['email'])]);
        }

        if (!$this->userAccountsEnabled) {
            throw new NotFoundException();
        }

        $this->validator->validateRequest($request, [
            'first_name' => 'required|string|max:50',
            'last_name' => 'required|string|max:50',
            // The shared policy (C2-03), as at signup.
            'password' => 'required|string|min:8|max:128'
                . '|regex:/\A[^\x00]*\z/D|uncommon_password',
        ]);

        /** @var object{token:string,first_name:string,last_name:string,password:string} */
        $payload = $request->getParsedBody();
        $cmd = new CreateUserCommand($invitation['email'], $payload->first_name, $payload->last_name);
        $cmd->setPassword($payload->password);
        $cmd->setIsEmailVerified(true);

        if ($ip = $request->getAttribute(ClientIpMiddleware::class)) {
            $cmd->setIp($ip);
        }

        try {
            return new AuthResponse($this->dispatcher->dispatch($cmd));
        } catch (EmailTakenException $th) {
            throw new HttpException(statusCode: StatusCode::CONFLICT, param: 'email', previous: $th);
        }
    }

    private function hasAccount(string $email): bool
    {
        try {
            $this->dispatcher->dispatch(new ReadUserCommand($email));
            return true;
        } catch (UserNotFoundException) {
            return false;
        }
    }
}

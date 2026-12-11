<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\Api\Auth\AuthResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Application\Commands\UpdatePasswordCommand;
use User\Application\Services\AuthenticationRateLimiter;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\Exceptions\UserNotFoundException;

#[Route(path: '/password', method: RequestMethod::PUT)]
#[Route(path: '/password', method: RequestMethod::POST)]
class ChangePasswordRequestHandler extends AccountApi implements
    RequestHandlerInterface
{
    /**
     * @param Validator $validator
     * @param Dispatcher $dispatcher
     * @return void
     */
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private AuthenticationRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws ValidationException
     * @throws HttpException
     * @throws NoHandlerFoundException
     * @throws UserNotFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        if ($this->rateLimiter->consumeReauthentication((string) $user->getId()->getValue()) > 0) {
            throw new HttpException('Too many requests. Please try again later.', StatusCode::TOO_MANY_REQUESTS);
        }

        $cmd = new UpdatePasswordCommand(
            $user,
            $payload->current_password,
            $payload->password
        );

        try {
            $user = $this->dispatcher->dispatch($cmd);
        } catch (InvalidPasswordException $th) {
            throw new HttpException(
                $th->getCode() == InvalidPasswordException::TYPE_SAME_AS_OLD
                    ? 'The new password must be different from the old one.'
                    : 'The password you entered is incorrect.',
                StatusCode::FORBIDDEN,
                'password',
                $th
            );
        }

        return new AuthResponse($user);
    }

    /**
     * @param ServerRequestInterface $req
     * @return void
     * @throws ValidationException
     */
    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'current_password' => 'required|string|max:128'
                . '|regex:/\A[^\x00]*\z/D',
            // Not a common password: the shared policy (C2-03).
            'password' => 'required|string|min:8|max:128'
                . '|regex:/\A[^\x00]*\z/D|uncommon_password'
        ]);
    }
}

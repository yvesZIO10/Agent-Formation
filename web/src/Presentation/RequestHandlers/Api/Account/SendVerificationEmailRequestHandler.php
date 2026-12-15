<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Application\Commands\RequestEmailVerificationCommand;
use User\Domain\Entities\UserEntity;

#[Route(path: '/verification', method: RequestMethod::POST)]
class SendVerificationEmailRequestHandler extends AccountApi implements
    RequestHandlerInterface
{
    private const MAX_PER_15MIN = 3;

    public function __construct(
        private Dispatcher $dispatcher,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $decision = $this->limiter->consume('email-verification-user', (string) $user->getId()->getValue(), self::MAX_PER_15MIN, 900);
        if (!$decision->allowed) {
            return new JsonResponse(
                ['code' => 'too_many_requests', 'message' => 'Too many verification emails requested. Try again in a few minutes.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $decision->retryAfter)],
            );
        }

        $cmd = new RequestEmailVerificationCommand($user);
        $this->dispatcher->dispatch($cmd);

        return new EmptyResponse();
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Auth;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\CaptchaMiddleware;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Application\Commands\CreatePasswordRecoveryCommand;
use User\Domain\Exceptions\UserNotFoundException;
use User\Application\Services\PasswordRecoveryRateLimiter;

/**
 * Class CreatePasswordRecoveryRequestHandler
 *
 * A class representing an API route for creating password recovery requests.
 */
#[Middleware(ClientIpMiddleware::class)]
#[Middleware(CaptchaMiddleware::class)]
#[Route(path: '/recovery', method: RequestMethod::POST)]
class CreatePasswordRecoveryRequestHandler extends AuthApi implements
    RequestHandlerInterface
{
    /**
     * Constructs an instance of this class, initializing validator and
     * dispatcher
     *
     * @param Validator $validator The validator object used to validate the
     * request data
     * @param Dispatcher $dispatcher The dispatcher object used to dispatch
     * CommandBus commands
     */
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private PasswordRecoveryRateLimiter $rateLimiter,
    ) {
    }

    /**
     * Handles incoming server requests
     *
     * Validates the request, parses email payload from the request body, and
     * attempts to dispatch a password recovery command. Unknown accounts and
     * known accounts deliberately receive the same response.
     *
     * @param ServerRequestInterface $request The incoming server request
     * @return ResponseInterface Returns an empty response after successful
     * execution of password recovery command
     * @throws ValidationException Thrown if validation fails
     * @throws NoHandlerFoundException Thrown if no appropriate handler is found
     * for the dispatched command
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $retryAfter = $this->rateLimiter->consumeRequest(
            (string) $payload->email,
            (string) ($request->getAttribute(ClientIpMiddleware::class) ?: 'unknown')
        );
        if ($retryAfter > 0) {
            return new JsonResponse(
                ['message' => function_exists('__') ? __('Too many requests. Please try again later.') : 'Trop de tentatives. Veuillez réessayer plus tard.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $retryAfter]
            );
        }

        $cmd = new CreatePasswordRecoveryCommand(
            $payload->email
        );

        try {
            $this->dispatcher->dispatch($cmd);
        } catch (UserNotFoundException) {
            // Deliberately return the same response for unknown accounts.
            // This endpoint must not be usable for email enumeration.
        }

        return new EmptyResponse();
    }

    /**
     * Performs request validation
     *
     * Calls the validator to check if all requirements are met, in this case
     * verifies `email` field is required and valid.
     *
     * @param ServerRequestInterface $req The incoming server request to validate
     * @throws ValidationException Throws validation exception if validation
     * fails
     */
    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'email' => 'required|email',
        ]);
    }
}

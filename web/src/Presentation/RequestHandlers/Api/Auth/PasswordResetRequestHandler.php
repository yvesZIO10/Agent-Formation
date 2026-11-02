<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Auth;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\Api\Auth\PasswordResetResponseFactory;
use Presentation\Security\PasswordResetRequestGuard;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Services\PasswordResetWorkflow;

/**
 * Class PasswordResetRequestHandler
 *
 * A class representing an API route for resetting user passwords.
 */
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/recovery/[uuid:id]', method: RequestMethod::POST)]
class PasswordResetRequestHandler extends AuthApi implements
    RequestHandlerInterface
{
    /**
     * Constructs an instance of this class.
     */
    public function __construct(
        private PasswordResetRequestGuard $guard,
        private PasswordResetWorkflow $workflow,
        private PasswordResetResponseFactory $responses,
    ) {
    }

    /**
     * Handles incoming server requests
     *
     * Validates the browser origin and scoped recovery cookie, applies the
     * password-reset workflow, and returns a secret-free response.
     *
     * @param ServerRequestInterface $request The incoming server request
     * @return ResponseInterface Returns an empty response after successful
     * execution of password reset command
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (string) $request->getAttribute('id');
        if (!$this->guard->isSameOrigin($request)) {
            $this->workflow->recordRejected($userId, 'cross_origin');

            return $this->responses->crossOrigin();
        }

        $recoveryToken = $this->guard->recoveryToken(
            $request,
            $userId,
        );
        if ($recoveryToken === null) {
            $this->workflow->recordRejected($userId, 'missing_exchange');

            return $this->responses->invalid($userId);
        }

        $result = $this->workflow->reset(
            $userId,
            $recoveryToken,
            $this->guard->validatedPassword($request),
            (string) (
                $request->getAttribute(ClientIpMiddleware::class) ?: 'unknown'
            ),
        );

        return $this->responses->fromResult($userId, $result);
    }
}

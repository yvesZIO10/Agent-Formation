<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Composio\Application\ComposioConnectionService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\AuthorizationMiddleware;
use Presentation\Middlewares\EmailVerificationMiddleware;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\OAuthRedirectUriPolicy;

/**
 * Sends a person to Composio's hosted consent page for one toolkit.
 *
 * A GET with an effect, like the Microsoft delegated start it mirrors: the
 * pending row it creates is idempotent, and the person has to end up on
 * another origin, which a JSON response cannot do on its own.
 *
 * The base class is what puts the signed-in person on the request. Without
 * it this route ran outside the whole stack — no user, so it bounced every
 * visitor to the login page, and no exception, locale or security-header
 * middleware either.
 */
#[Route(path: '/composio/connexion/[*:toolkit]', method: RequestMethod::GET)]
#[Middleware(AuthorizationMiddleware::class)]
#[Middleware(EmailVerificationMiddleware::class)]
final class ComposioConnectionRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    private const RETURN_PATH = '/composio/retour';
    private const CONNECTIONS_PAGE = '/app/settings/connections';

    public function __construct(
        private ComposioConnectionService $connections,
        private OAuthRedirectUriPolicy $redirects,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $toolkit = (string) $request->getAttribute('toolkit');

        if (!$user instanceof UserEntity) {
            return new RedirectResponse('/login');
        }

        $workspace = $user->getCurrentWorkspace();
        if ($workspace === null) {
            return new RedirectResponse(self::CONNECTIONS_PAGE . '?error=workspace');
        }

        try {
            $redirect = $this->connections->start(
                $user,
                $workspace,
                $toolkit,
                $this->callbackUrl($toolkit),
            );
        } catch (Throwable $exception) {
            $this->logger?->error('Composio connection could not be started.', [
                'toolkit' => $toolkit,
                'exception' => $exception,
            ]);

            return new RedirectResponse(self::CONNECTIONS_PAGE . '?error=unavailable');
        }

        return new RedirectResponse($redirect);
    }

    /**
     * Built from the configured site address, never from the request.
     *
     * The incoming Host header is attacker-controlled, and this address is
     * handed to Composio as where to send the person back with their fresh
     * authorization. The same policy already guards every SSO return.
     */
    private function callbackUrl(string $toolkit): string
    {
        return $this->redirects->forPath(
            self::RETURN_PATH . '?toolkit=' . rawurlencode(strtolower(trim($toolkit)))
        );
    }
}

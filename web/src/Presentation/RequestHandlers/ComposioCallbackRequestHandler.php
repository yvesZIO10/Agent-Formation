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

/**
 * Where Composio sends the person back once its consent page is done.
 *
 * The return carries no proof of anything: the toolkit in the query only says
 * what to look at, and the state is read back from Composio for the signed-in
 * person. An abandoned or refused authorization therefore comes back as a
 * failure, not as a connection.
 *
 * Which is why the base class matters here: the signed-in person is the whole
 * identity of this return, and only the middleware stack puts them on the
 * request.
 */
#[Route(path: '/composio/retour', method: RequestMethod::GET)]
#[Middleware(AuthorizationMiddleware::class)]
#[Middleware(EmailVerificationMiddleware::class)]
final class ComposioCallbackRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    private const CONNECTIONS_PAGE = '/app/settings/connections';

    public function __construct(
        private ComposioConnectionService $connections,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $toolkit = (string) ($request->getQueryParams()['toolkit'] ?? '');

        if (!$user instanceof UserEntity) {
            return new RedirectResponse('/login');
        }

        $workspace = $user->getCurrentWorkspace();
        if ($workspace === null || trim($toolkit) === '') {
            return new RedirectResponse(self::CONNECTIONS_PAGE . '?error=unavailable');
        }

        try {
            $connected = $this->connections->complete($user, $workspace, $toolkit);
        } catch (Throwable $exception) {
            $this->logger?->error('Composio connection could not be completed.', [
                'toolkit' => $toolkit,
                'exception' => $exception,
            ]);

            return new RedirectResponse(self::CONNECTIONS_PAGE . '?error=unavailable');
        }

        return new RedirectResponse(
            self::CONNECTIONS_PAGE . ($connected ? '?connected=1' : '?error=refused')
        );
    }
}

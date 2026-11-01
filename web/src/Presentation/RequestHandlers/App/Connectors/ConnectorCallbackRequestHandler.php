<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\CompleteSignInCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Presentation\RequestHandlers\App\AppView;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/**
 * Where an authorization server sends a user back after they sign in to a
 * connector.
 *
 * Behind the app's sign-in like every other /app page: the state it is
 * given belongs to one user, and only that user may complete it.
 */
#[Route(path: '/connectors/callback', method: RequestMethod::GET)]
class ConnectorCallbackRequestHandler extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        try {
            /** @var ConnectionEntity $connection */
            $connection = $this->dispatcher->dispatch(
                new CompleteSignInCommand($user, $request->getQueryParams())
            );
        } catch (OAuthException $e) {
            return new ViewResponse(
                '/templates/app/connectors/callback.twig',
                ['message' => $e->getMessage()]
            );
        }

        return new RedirectResponse(
            '/app/settings/connections/' . $connection->getId()
        );
    }
}

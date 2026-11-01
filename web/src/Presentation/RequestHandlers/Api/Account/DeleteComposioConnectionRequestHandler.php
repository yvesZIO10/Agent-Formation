<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Composio\Application\ComposioConnectionService;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * Disconnects one toolkit for the signed-in person.
 *
 * A failure here is reported rather than swallowed: the person is told the
 * account is still connected instead of seeing it disappear from the screen
 * while the credential stays live at Composio.
 */
#[Route(path: '/composio/[*:toolkit]', method: RequestMethod::DELETE)]
final class DeleteComposioConnectionRequestHandler extends AccountApi implements RequestHandlerInterface
{
    public function __construct(
        private ComposioConnectionService $connections,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $toolkit = (string) $request->getAttribute('toolkit');

        if (!$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $workspace = $user->getCurrentWorkspace();
        if ($workspace === null) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        try {
            $this->connections->disconnect($user, $workspace, $toolkit);
        } catch (Throwable $exception) {
            $this->logger?->error('Composio connection could not be removed.', [
                'toolkit' => $toolkit,
                'exception' => $exception,
            ]);

            throw new HttpException(
                'The connection couldn’t be removed. Try again in a moment.',
                StatusCode::BAD_GATEWAY,
                errorCode: 'composio_unavailable',
            );
        }

        return new EmptyResponse();
    }
}

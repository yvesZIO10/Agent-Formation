<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Composio\Application\ComposioActionPermissions;
use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * The actions of one connected app and what the person decided for each
 * (k07): GET lists them, POST {action, permission} sets one.
 */
#[Route(path: '/composio/[*:toolkit]/actions', method: RequestMethod::GET)]
#[Route(path: '/composio/[*:toolkit]/actions', method: RequestMethod::POST)]
final class ComposioActionsRequestHandler extends AccountApi implements RequestHandlerInterface
{
    public function __construct(
        private ComposioActionPermissions $permissions,
        private ?LoggerInterface $logger = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $user instanceof UserEntity ? $user->getCurrentWorkspace() : null;
        if ($workspace === null) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $toolkit = (string) $request->getAttribute('toolkit');

        try {
            if ($request->getMethod() === RequestMethod::GET->value) {
                return new JsonResponse(['data' => $this->permissions->list($user, $workspace, $toolkit)]);
            }

            $body = (array) $request->getParsedBody();
            $this->permissions->set($user, $workspace, $toolkit, (string) ($body['action'] ?? ''), (string) ($body['permission'] ?? ''));

            return new EmptyResponse();
        } catch (DomainException) {
            throw new HttpException('This action can’t be set.', StatusCode::UNPROCESSABLE_ENTITY);
        } catch (Throwable $exception) {
            $this->logger?->error('Composio actions unavailable.', ['toolkit' => $toolkit, 'exception' => $exception]);
            throw new HttpException('The app’s actions are unavailable right now. Try again in a moment.', StatusCode::BAD_GATEWAY, errorCode: 'composio_unavailable');
        }
    }
}

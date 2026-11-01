<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Notifications;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** `?count=1` gives the unread count alone, for the bell's dot. */
#[Route(path: '/', method: RequestMethod::GET)]
final class ListNotificationsRequestHandler extends NotificationsApi implements RequestHandlerInterface
{
    public function __construct(private Notifications $notifications)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $userId = (string) $user->getId();
        $workspaceId = (string) $workspace->getId();

        return new JsonResponse([
            'unread' => $this->notifications->unread($userId, $workspaceId),
            'data' => ($request->getQueryParams()['count'] ?? null) ? [] : $this->notifications->latest($userId, $workspaceId),
        ]);
    }
}

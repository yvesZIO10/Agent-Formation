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

/** Marks lines read: `ids` named, or all of them without. */
#[Route(path: '/read', method: RequestMethod::POST)]
final class ReadNotificationsRequestHandler extends NotificationsApi implements RequestHandlerInterface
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
        $body = (array) $request->getParsedBody();
        $ids = isset($body['ids']) && is_array($body['ids']) ? $body['ids'] : null;

        $this->notifications->markRead((string) $user->getId(), (string) $workspace->getId(), $ids);

        return new JsonResponse(['unread' => $this->notifications->unread((string) $user->getId(), (string) $workspace->getId())]);
    }
}

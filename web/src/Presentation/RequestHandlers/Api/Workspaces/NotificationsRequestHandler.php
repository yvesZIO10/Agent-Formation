<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;

/** The bell of a member in a company: the latest lines and how many are unread; read, all of them or some. */
#[Route(path: '/[uuid:id]/notifications', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/notifications', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/notifications/[uuid:nid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/notifications/read', method: RequestMethod::POST)]
class NotificationsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Notifications $notifications,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));
        [$me, $ws] = [(string) $user->getId(), (string) $workspace->getId()];

        if ($request->getMethod() === RequestMethod::POST->value) {
            $body = (array) $request->getParsedBody();
            $this->notifications->markRead($me, $ws, isset($body['ids']) && is_array($body['ids']) ? $body['ids'] : null);
        } elseif ($request->getMethod() === RequestMethod::DELETE->value) {
            $nid = $request->getAttribute('nid');
            $this->notifications->delete($me, $ws, is_string($nid) && $nid !== '' ? $nid : null);
        }

        return new JsonResponse(
            ['object' => 'list', 'data' => $this->notifications->latest($me, $ws), 'unread' => $this->notifications->unread($me, $ws)],
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}

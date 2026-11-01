<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\DismissQuestionsCommand;
use Ai\Domain\Entities\MessageEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Resources\Api\MessageResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Domain\Entities\WorkspaceEntity;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\ToolAccessControl;
use User\Domain\Entities\UserEntity;

/**
 * Close a clarifying-questions card without answering it.
 *
 * Deliberately not part of MessageApi: that endpoint always streams a
 * generation, and the whole point here is that nothing is generated. The user
 * gets the composer back and takes the next turn themselves.
 */
#[Route(path: '/[uuid:cid]/messages/[uuid:mid]/dismiss', method: RequestMethod::POST)]
class MessageDismissApi extends ConversationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ToolAccessControl $tools,
        private LibraryItemAccessControl $itemAc,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->tools->denyUnlessChatGranted($ws);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $this->itemAc->denyUnlessGranted(
            Permission::LIBRARY_ITEM_EDIT,
            $user,
            $request->getAttribute('cid')
        );

        $cmd = new DismissQuestionsCommand(
            $ws,
            $request->getAttribute('cid'),
            $request->getAttribute('mid'),
        );

        /** @var MessageEntity */
        $message = $this->dispatcher->dispatch($cmd);

        return new JsonResponse(new MessageResource($message));
    }
}

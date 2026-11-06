<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A thread, with what it showed so far and where its events stand. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]', method: RequestMethod::GET)]
class ConversationRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationEvents $events,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $conversation = $this->conversation($this->em, $request, $this->workspace($this->ac, $request));
        // Messages first, the last event after: an answer finished in between is whole and
        // ended before that event; one still written shows its text up to it, then reads on.
        $messages = $this->turns->messages($conversation);
        $calls = $this->em->getRepository(ConversationToolCallEntity::class)->findBy(['conversation' => $conversation]);
        $last = $this->events->last($conversation);

        return new JsonResponse(ConversationResource::thread(
            $conversation,
            $messages,
            $calls,
            $last,
            $this->turns->callView(...),
            fn(string $messageId): string => $this->events->textSoFar($conversation, $messageId, $last),
        ));
    }
}

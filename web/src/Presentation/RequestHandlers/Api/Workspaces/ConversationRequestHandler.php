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
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A thread, with what it showed so far and where its events stand; or its title and folder, changed. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]', method: RequestMethod::DELETE)]
class ConversationRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationEvents $events,
        private Validator $validator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);

        if ($request->getMethod() === RequestMethod::DELETE->value) {
            if ($conversation->getTurnStartedAt() !== null && !$this->turns->claim($conversation)) {
                throw $this->busy();
            }
            $this->em->remove($conversation);

            return new EmptyResponse();
        }

        if ($request->getMethod() === RequestMethod::PATCH->value) {
            $this->validator->validateRequest($request, [
                'title' => 'nullable|string|max:200',
                'folder_id' => 'nullable|string|uuid',
                'pinned' => 'nullable|boolean',
            ]);
            $body = $request->getParsedBody();
            if (isset($body->title) && trim((string) $body->title) !== '') {
                $conversation->rename((string) $body->title);
            }
            if (isset($body->pinned)) {
                $conversation->pin((bool) $body->pinned);
            }
            if (property_exists($body, 'folder_id')) {
                $conversation->moveTo($body->folder_id === null
                    ? null
                    : $this->folder($this->em, $request, $workspace, (string) $body->folder_id, 'folder_id'));
            }

            return new JsonResponse(ConversationResource::summary($conversation));
        }

        // Messages first, the last event after: an answer finished in between is whole and
        // ended before that event; one still written shows its text up to it, then reads on.
        $messages = $this->turns->messages($conversation);
        $calls = $this->em->getRepository(ConversationToolCallEntity::class)->findBy(['conversation' => $conversation]);
        $last = $this->events->last($conversation);
        $files = [];
        foreach ($this->turns->filesOf($conversation) as $file) {
            if ($file->getMessage() !== null) {
                $files[(string) $file->getMessage()->getId()][] = ConversationTurns::fileView($file);
            }
        }

        return new JsonResponse(ConversationResource::thread(
            $conversation,
            $messages,
            $calls,
            $last,
            $this->turns->callView(...),
            fn(string $messageId): string => $this->events->textSoFar($conversation, $messageId, $last),
            $files,
            fn(string $messageId): string => $this->events->thinkingSoFar($conversation, $messageId, $last),
        ));
    }
}

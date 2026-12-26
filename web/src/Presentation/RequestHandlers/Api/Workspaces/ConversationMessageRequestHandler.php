<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\Credits;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * Updates a message:
 * - On an assistant answer: rates it (up / down / null).
 * - On a user prompt: edits its text in place, truncates subsequent turns, and replays Claude cleanly.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/messages/[uuid:mid]', method: RequestMethod::PATCH)]
class ConversationMessageRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationWorks $works,
        private ConversationEvents $events,
        private AfterResponse $after,
        private Credits $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $message = $this->em->find(ConversationMessageEntity::class, new Id($request->getAttribute('mid')));
        if (!$message instanceof ConversationMessageEntity || $message->getConversation() !== $conversation) {
            throw new NotFoundException(param: 'mid');
        }

        if ($message->getRole() === MessageRole::USER && !$message->isToolResults()) {
            $this->ensureSubscribed($workspace);
            $user = $this->user($request);
            $this->credits->assertCanConsume($workspace, null, $user->getId());
            $this->validator->validateRequest($request, ['text' => 'required|string|max:20000']);
            $text = trim((string) $request->getParsedBody()->text);

            $since = $this->events->last($conversation);
            if (!$this->works->lockAtRest($conversation)) {
                throw $this->busy();
            }
            try {
                $work = $this->turns->editAndTruncate($conversation, $user, $message, $text);
            } finally {
                $this->works->unlock($conversation);
            }
            $this->after->later($this->turns->later($work));

            return new JsonResponse([
                'message_id' => (string) $message->getId(),
                'text' => $text,
                'after' => $since,
            ], StatusCode::ACCEPTED);
        }

        if ($message->getRole() !== MessageRole::ASSISTANT) {
            throw new NotFoundException(param: 'mid');
        }

        $this->validator->validateRequest($request, ['feedback' => 'nullable|string|in:up,down']);
        $message->rate($request->getParsedBody()->feedback ?? null);

        return new JsonResponse(['id' => (string) $message->getId(), 'feedback' => $message->getFeedback()]);
    }
}

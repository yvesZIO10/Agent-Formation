<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The creator writes; Claude answers after the response, in the same
 * process. The page reads the answer from the events: closing it stops
 * nothing.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/messages', method: RequestMethod::POST)]
class ConversationMessagesRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationEvents $events,
        private AfterResponse $after,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $this->validator->validateRequest($request, [
            'text' => 'required|string|max:20000',
            'model' => 'nullable|string|in:' . implode(',', ConversationTurns::MODELS),
        ]);
        $text = trim((string) $request->getParsedBody()->text);
        $model = $request->getParsedBody()->model ?? null;

        $since = $this->events->last($conversation);
        if (!$this->turns->claim($conversation)) {
            throw $this->busy();
        }
        $user = $this->user($request);
        try {
            if ($model !== null) {
                $conversation->useModel($model);
            }
            $message = $this->turns->say($conversation, $user, $text);
        } catch (\Throwable $e) {
            $this->turns->release($conversation);
            throw $e;
        }
        $this->after->later($this->turns->later($conversation, $user));

        return new JsonResponse([
            'message_id' => (string) $message->getId(),
            // The events of this turn come after this one.
            'after' => $since,
        ], StatusCode::ACCEPTED);
    }
}

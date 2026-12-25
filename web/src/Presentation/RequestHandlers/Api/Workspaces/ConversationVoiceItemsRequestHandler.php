<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Infrastructure\LiveSessions;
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
 * What was said in the voice mode, written in the thread as text. The
 * tokens of an answer come from the browser (`response.completed` of the brain): declared,
 * not measured.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/voice/items', method: RequestMethod::POST)]
class ConversationVoiceItemsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationWorks $works,
        private LiveSessions $sessions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $this->validator->validateRequest($request, [
            'role' => 'required|string|in:user,assistant',
            'text' => 'required|string|max:20000',
            'input_tokens' => 'nullable|integer|min:0',
            'output_tokens' => 'nullable|integer|min:0',
        ]);
        $body = $request->getParsedBody();

        // Not while the agent works here, or is about to: what the voice says would land inside its answers.
        if (!$this->works->lockAtRest($conversation)) {
            throw $this->busy();
        }
        try {
            $message = $this->turns->spoken(
                $conversation,
                MessageRole::from((string) $body->role),
                trim((string) $body->text),
                $this->sessions->model(),
                (int) ($body->input_tokens ?? 0),
                (int) ($body->output_tokens ?? 0),
            );
        } finally {
            $this->works->unlock($conversation);
        }

        return new JsonResponse(['message_id' => (string) $message->getId()], StatusCode::CREATED);
    }
}

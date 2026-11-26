<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationTurns;
use Conversation\Infrastructure\LiveSessions;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A tool GPT called at the voice, run here with the rights of the creator.
 * One that waits for a click is not run: the card shows, and GPT reads that
 * the creator must click (criterion 14).
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/voice/tools', method: RequestMethod::POST)]
class ConversationVoiceToolsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private LiveSessions $sessions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $this->validator->validateRequest($request, [
            'call_id' => 'required|string|max:64',
            'name' => 'required|string|max:64',
            'arguments' => 'nullable|string|max:200000',
            'input_tokens' => 'nullable|integer|min:0',
            'output_tokens' => 'nullable|integer|min:0',
        ]);
        $body = $request->getParsedBody();
        // The id goes back to Claude as a tool_use id: the same alphabet.
        if (preg_match('/^[A-Za-z0-9_-]+$/', (string) $body->call_id) !== 1) {
            throw new ValidationException('Invalid call id.', 'call_id');
        }
        $input = json_decode(trim((string) ($body->arguments ?? '')) ?: '{}', true);
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            throw new ValidationException('The arguments must be a JSON object.', 'arguments');
        }

        // Verify no Claude text turn is running, then release immediately before long tool execution
        // (spokenTool re-acquires a brief ~10ms lock only for the atomic DB commit).
        if (!$this->turns->claimWithRetry($conversation)) {
            throw $this->busy();
        }
        $this->turns->release($conversation);

        $call = $this->turns->spokenTool(
            $conversation,
            $this->user($request),
            (string) $body->call_id,
            (string) $body->name,
            $input,
            $this->sessions->model(),
            (int) ($body->input_tokens ?? 0),
            (int) ($body->output_tokens ?? 0),
        );

        return new JsonResponse([
            'message_id' => (string) $call->getMessage()->getId(),
            'tool_call' => $this->turns->callView($call),
            // What GPT reads as the output of its function.
            'output' => json_encode(
                $call->isPending() ? ConversationTurns::WAITING_FOR_CLICK : ($call->getResult() ?? []),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            ),
        ]);
    }
}

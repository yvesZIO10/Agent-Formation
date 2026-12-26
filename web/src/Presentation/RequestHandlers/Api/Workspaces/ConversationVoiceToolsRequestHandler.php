<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\CreditMeter;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\AfterResponse;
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
use User\Domain\Entities\UserEntity;

/**
 * A tool the voice called, run here with the rights of the creator. One that waits for a click is not run: the card
 * shows, and the voice reads that the creator must click (criterion 14). A long work goes to the agent of the thread.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/voice/tools', method: RequestMethod::POST)]
class ConversationVoiceToolsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationWorks $works,
        private ConversationToolbox $toolbox,
        private ConversationEvents $events,
        private AfterResponse $after,
        private CreditMeter $meter,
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

        [$user, $name] = [$this->user($request), (string) $body->name];
        if ($name === ConversationToolbox::ASK_AGENT) {
            return $this->askAloud($conversation, $user, $input['request'] ?? null);
        }
        if ($name === ConversationToolbox::STOP_AGENT) {
            return $this->stop($conversation);
        }
        // The thread is held no longer than a look: a tool may be long, and spokenTool() takes it again to write in it.
        $atWork = !$this->works->lockAtRest($conversation);
        if (!$atWork) {
            $this->works->unlock($conversation);
        }
        $refusal = $this->toolbox->refusedToVoice($name, $input, $atWork);
        if ($refusal !== null || $atWork) {
            // The voice did nothing, or only looked while the agent writes in the thread: it keeps nothing of it.
            return new JsonResponse(['output' => self::output($refusal === null
                ? $this->toolbox->call($name, $conversation, $user, $input)[0]
                : ['error' => $refusal])]);
        }

        $call = $this->turns->spokenTool(
            $conversation,
            $user,
            (string) $body->call_id,
            $name,
            $input,
            $this->sessions->model(),
            (int) ($body->input_tokens ?? 0),
            (int) ($body->output_tokens ?? 0),
        );

        return new JsonResponse([
            'message_id' => (string) $call->getMessage()->getId(),
            'tool_call' => $this->turns->callView($call),
            'output' => self::output($call->isPending() ? ConversationTurns::WAITING_FOR_CLICK : ($call->getResult() ?? [])),
        ]);
    }

    /** What the creator asked aloud, for the agent of the thread: carried once the response is sent, as what they write. */
    private function askAloud(ConversationEntity $conversation, UserEntity $user, mixed $asked): ResponseInterface
    {
        $asked = is_string($asked) ? trim($asked) : '';
        if ($asked === '') {
            return new JsonResponse(['output' => self::output(['error' => 'Écris dans `request` ce que le créateur demande.'])]);
        }
        // Crédit unifié: with nothing left, refused before the thread says that it is taken care of (402).
        $this->meter->assertCanPay($conversation->getWorkspace(), $user);
        $since = $this->events->last($conversation);
        try {
            [$note, $work] = $this->turns->askAloud($conversation, $user, $asked);
        } catch (ToolRefusal $e) {
            return new JsonResponse(['output' => self::output(['error' => $e->getMessage()])]);
        }
        $this->after->later($this->turns->later($work));

        return new JsonResponse([
            'message_id' => (string) $note->getId(),
            // The events of this work come after this one.
            'after' => $since,
            // Said back: the page adds the end of a sentence that the voice had not heard yet.
            'output' => self::output(['transmis' => $asked, 'suite' => 'L\'agent s\'y met pendant que vous parlez : dis que c\'est lancé, pas que c\'est fait. Tu seras prévenu à la fin.']),
        ]);
    }

    /** As the button does (ConversationStopRequestHandler). */
    private function stop(ConversationEntity $conversation): ResponseInterface
    {
        $atWork = $this->works->isActive($conversation);
        foreach ($this->turns->halt($conversation, 'stop') as $work) {
            $this->after->later($this->turns->later($work));
        }

        return new JsonResponse(['output' => self::output($atWork ? ['arrete' => true] : ['arrete' => false, 'raison' => 'L\'agent ne travaille pas en ce moment.'])]);
    }

    /**
     * What the voice reads as the output of its function.
     *
     * @param array<string,mixed> $result
     */
    private static function output(array $result): string
    {
        return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}

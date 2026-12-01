<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\LearnerAssistant;
use Conversation\Infrastructure\LiveSessions;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;

/**
 * Records spoken exchanges from Learner Live Voice mode into `learner_question`
 * so live spoken Q&A seamlessly persists in the learner's assistant history.
 */
#[Route(path: '/[uuid:id]/assistant/voice/items', method: RequestMethod::POST)]
class AssistantVoiceItemsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private LearnerAssistant $assistant,
        private LiveSessions $sessions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(
                message: 'This company has no active subscription.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'subscription_required',
            );
        }

        $this->validator->validateRequest($request, [
            'role' => 'required|string|in:user,assistant',
            'text' => 'required|string|max:20000',
            'input_tokens' => 'nullable|integer|min:0',
            'output_tokens' => 'nullable|integer|min:0',
        ]);
        $body = (array) $request->getParsedBody();
        $role = (string) $body['role'];
        $text = trim((string) $body['text']);

        // User speech is acknowledged immediately; the complete Q&A row is stored once the assistant finishes replying.
        if ($role === 'user') {
            return new JsonResponse(['message_id' => 'voice-user-' . Uuid::uuid7()->toString()], StatusCode::CREATED);
        }

        // Enforce the exact same daily quota on voice Q&A turns as on written Q&A turns.
        if ($this->assistant->askedToday($user) >= $this->assistant->settings()['daily_limit']) {
            throw new HttpException(
                message: 'You have asked every question of the day.',
                statusCode: StatusCode::TOO_MANY_REQUESTS,
                errorCode: 'too_many_questions',
            );
        }

        $courses = $this->assistant->readableIn($workspace, $user);
        $allowedSops = array_map('strtolower', $this->assistant->readableSopIds($workspace, $user));
        $course = is_string($body['course'] ?? null) && Uuid::isValid($body['course']) && in_array(strtolower($body['course']), $courses, true)
            ? strtolower($body['course'])
            : null;
        $lesson = $course !== null && is_string($body['lesson'] ?? null) && Uuid::isValid($body['lesson'])
            ? strtolower($body['lesson'])
            : null;
        $question = is_string($body['question'] ?? null) && trim($body['question']) !== ''
            ? trim($body['question'])
            : 'Question vocale';
        $sources = is_array($body['sources'] ?? null) ? $body['sources'] : [];
        // Normalize stdClass items (from JsonBodyParserMiddleware) and keep BOTH readable courses AND ACL-verified SOP citations.
        $sources = array_values(array_filter(
            array_map(static fn(mixed $s): mixed => is_object($s) ? (array) $s : $s, $sources),
            static function (mixed $s) use ($courses, $allowedSops): bool {
                if (!is_array($s)) {
                    return false;
                }
                if (is_string($s['course'] ?? null) && in_array(strtolower($s['course']), $courses, true)) {
                    return true;
                }
                if (($s['kind'] ?? '') === 'sop' && is_string($s['sop_id'] ?? null) && in_array(strtolower($s['sop_id']), $allowedSops, true)) {
                    return true;
                }

                return false;
            },
        ));

        $item = $this->assistant->recordVoiceTurn(
            $workspace,
            $user,
            $question,
            $text,
            $sources,
            $course,
            $lesson,
            $this->sessions->model(),
            (int) ($body['input_tokens'] ?? 0),
            (int) ($body['output_tokens'] ?? 0),
        );

        return new JsonResponse(['message_id' => $item['id'], 'item' => $item], StatusCode::CREATED);
    }
}

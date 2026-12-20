<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\Credits;
use Billing\Application\Services\LiveVoices;
use Billing\Application\Services\PlanEntitlements;
use Assistant\Application\LearnerAssistant;
use Conversation\Infrastructure\LiveSessions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Opens a live WebRTC voice session for the Learner Assistant, strictly scoped
 * to the courses this learner or marketplace buyer may read (no creator tools).
 */
#[Route(path: '/[uuid:id]/assistant/voice/session', method: RequestMethod::POST)]
class AssistantVoiceSessionRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private LearnerAssistant $assistant,
        private LiveSessions $sessions,
        private Connection $db,
        private Credits $credits,
        private LiveVoices $voices,
        private PersistentRateLimiter $limiter,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_LEARNER_ASSISTANT);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_VOICE_MODE);
        // Crédit unifié: no voice opens for a company with no credit left (402, credits_exhausted).
        $this->credits->assertCanConsume($workspace, null, $user->getId());
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(
                message: 'This company has no active subscription.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'subscription_required',
            );
        }

        $this->validator->validateRequest($request, ['sdp' => 'nullable|string|max:65536']);
        $body = (array) $request->getParsedBody();
        $google = $this->sessions->usesSocket('assistant');
        // Without an offer the browser asks who speaks: Google opens at once, OpenAI waits for its WebRTC offer.
        if (trim((string) ($body['sdp'] ?? '')) === '' && !$google) {
            return new JsonResponse(['transport' => 'webrtc']);
        }
        // Audit sécurité du 11/12: a buyer of the market spends the seller's credit; a call now and then, not a script.
        if (!$this->limiter->consume('live-voice-open', $user->getId()->getValue()->toString(), LiveVoices::OPENS_LIMIT, LiveVoices::OPENS_WINDOW)->allowed) {
            throw new HttpException(
                message: 'Trop de sessions vocales ouvertes en peu de temps : réessayez dans quelques minutes.',
                statusCode: StatusCode::TOO_MANY_REQUESTS,
                errorCode: 'too_many_voice_sessions',
            );
        }
        $courses = $this->assistant->readableIn($workspace, $user);
        [$course, $lesson] = $this->resolveScope($body, $courses, $workspace, $user);
        $ctx = $this->assistant->voiceContext($workspace, $user, $courses, $course, $lesson);

        try {
            $session = $google
                ? $this->sessions->openLearnerGoogle($ctx['history'], $ctx['reading'], $ctx['extracts'])
                : $this->sessions->openLearner((string) $body['sdp'], $ctx['history'], $ctx['reading'], $ctx['extracts']);
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'voice_unavailable',
            );
        }
        $session['voice_id'] = $this->voices->open($workspace, $user, LiveSessions::meteredModel($session), call: $session['call'] ?? null);

        return new JsonResponse(LiveSessions::toClientPayload($session));
    }

    /**
     * @param array<mixed> $body
     * @param list<string> $courses
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveScope(array $body, array $courses, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $id = static fn(string $key): ?string => is_string($body[$key] ?? null) && Uuid::isValid($body[$key]) ? strtolower($body[$key]) : null;
        $course = $id('course');
        if ($course !== null && !in_array($course, $courses, true)) {
            throw new NotFoundException(param: 'course');
        }
        $lesson = $course === null ? null : $id('lesson');
        if ($lesson !== null) {
            $found = $this->db->fetchOne(
                'SELECT 1 FROM lesson l JOIN course_section s ON s.id = l.course_section_id WHERE l.id = ? AND s.course_id = ? AND l.workspace_id = ?',
                [Uuid::fromString($lesson)->getBytes(), Uuid::fromString((string) $course)->getBytes(), $workspace->getId()->getValue()->getBytes()],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
            ) !== false;
            if (!$found || !$this->assistant->isLessonAccessible($workspace, $user, (string) $course, $lesson)) {
                throw new NotFoundException(param: 'lesson');
            }
        }

        return [$course, $lesson];
    }
}

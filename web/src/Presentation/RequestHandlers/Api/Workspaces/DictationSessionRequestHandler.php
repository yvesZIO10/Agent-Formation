<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\Credits;
use Billing\Application\Services\LiveVoices;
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
use RuntimeException;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Domain\Entities\UserEntity;

/**
 * Opens a real-time WebRTC transcription-only dictation session (`gpt-4o-mini-transcribe`)
 * for any subscribed workspace member or marketplace buyer. Used by both Creator Chat and
 * Learner Assistant composers so words stream live as the user speaks.
 */
#[Route(path: '/[uuid:id]/dictation/session', method: RequestMethod::POST)]
class DictationSessionRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    private const MAX_SESSIONS_PER_HOUR = 30;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private LiveSessions $sessions,
        private Credits $credits,
        private LiveVoices $voices,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));
        // Crédit unifié: no voice opens for a company with no credit left (402, credits_exhausted).
        $this->credits->assertCanConsume($workspace, null, $user->getId());
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(
                message: 'This company has no active subscription.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'subscription_required',
            );
        }
        $decision = $this->limiter->consume('dictation-session-user', (string) $user->getId(), self::MAX_SESSIONS_PER_HOUR, 3600);
        if (!$decision->allowed) {
            return new JsonResponse(
                ['code' => 'too_many_requests', 'message' => 'Too many dictation sessions started. Try again later.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $decision->retryAfter)],
            );
        }

        $this->validator->validateRequest($request, ['sdp' => 'required|string|max:65536']);
        $body = (array) $request->getParsedBody();
        $sdp = (string) ($body['sdp'] ?? '');
        $language = is_string($body['language'] ?? null) ? $body['language'] : 'fr';

        try {
            $session = $this->sessions->openDictation($sdp, $language);
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'dictation_realtime_unavailable',
            );
        }
        $session['voice_id'] = $this->voices->open($workspace, $user, $session['model']);

        return new JsonResponse($session);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AgentLimits;
use Ai\Application\AiModels;
use Billing\Application\Services\Credits;
use Billing\Application\Services\LiveVoices;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Infrastructure\LiveSessions;
use Doctrine\ORM\EntityManagerInterface;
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

/** The voice mode opens: the browser's SDP offer goes to GPT-Live with the key of the platform, which never leaves the server. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/voice/session', method: RequestMethod::POST)]
class ConversationVoiceSessionRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private LiveSessions $sessions,
        private Credits $credits,
        private LiveVoices $voices,
        private PersistentRateLimiter $limiter,
        private AgentLimits $limits,
        private AiModels $models,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_VOICE_MODE);
        $this->limits->assertRunning($workspace->getId());
        // Crédit unifié: no voice opens for a company with no credit left (402, credits_exhausted).
        $this->credits->assertCanConsume($workspace, null, $request->getAttribute(\User\Domain\Entities\UserEntity::class)?->getId());
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $this->validator->validateRequest($request, ['sdp' => 'nullable|string|max:65536']);
        // The one of the agent, for what the voice hands over to it.
        $this->useAskedModel($this->models, $conversation, $request);
        $offer = trim((string) ($request->getParsedBody()->sdp ?? ''));
        $conversation->useTimezone($request->getParsedBody()->timezone ?? null);
        // Without an offer the browser asks who speaks: WebSocket providers open at once, OpenAI waits for its WebRTC offer.
        if ($offer === '' && !$this->sessions->usesSocket()) {
            return new JsonResponse(['transport' => 'webrtc']);
        }
        $user = $request->getAttribute(\User\Domain\Entities\UserEntity::class);
        if ($user !== null && !$this->limiter->consume('live-voice-open', $user->getId()->getValue()->toString(), LiveVoices::OPENS_LIMIT, LiveVoices::OPENS_WINDOW)->allowed) {
            throw new HttpException(
                message: 'Trop de sessions vocales ouvertes en peu de temps : réessayez dans quelques minutes.',
                statusCode: StatusCode::TOO_MANY_REQUESTS,
                errorCode: 'too_many_voice_sessions',
            );
        }
        try {
            $session = $this->sessions->usesSocket()
                ? $this->sessions->openGoogle($conversation)
                : $this->sessions->open($conversation, $offer);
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
}

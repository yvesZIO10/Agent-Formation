<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Conversation\Infrastructure\LiveSessions;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Learning\Application\WebinarBroadcastService;
use Learning\Application\WebinarLiveSessions;
use Billing\Application\Services\LiveVoices;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnauthorizedException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Public Registrant Live Webinar Room API (`/api/public/webinars/{slug}/live/*`) (Lot 10, PR 3).
 * Every call requires the registrant's personal access token matched via SHA-256 hash.
 */
#[Path('/api/public/webinars')]
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/[:slug]/live/state', method: RequestMethod::GET)]
#[Route(path: '/[:slug]/live/deck.pdf', method: RequestMethod::GET)]
#[Route(path: '/[:slug]/live/audio', method: RequestMethod::GET)]
#[Route(path: '/[:slug]/live/sync', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/questions', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/questions/[uuid:qid]/upvote', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/questions/answer-next', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/session', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/tools', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/turns', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/polls/[uuid:sid]/vote', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/component-polls/vote', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/browser/start', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/live/browser/close', method: RequestMethod::POST)]
class PublicWebinarLiveRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public const SESSIONS_PER_HOUR_IP = 10;
    public const SESSIONS_PER_HOUR_TOKEN = 6;
    public const EVENTS_PER_10MIN_IP = 120;

    public function __construct(
        private WebinarLiveSessions $live,
        private WebinarBroadcastService $broadcast,
        private PersistentRateLimiter $limiter,
        private LiveVoices $voices,
        private WorkspaceScope $scope,
        private WorkspaceAccessControl $ac,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $slug = (string) $request->getAttribute('slug');
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        $body = self::body($request);
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        $clientIp = is_string($ip) && $ip !== '' ? $ip : 'unknown';
        $token = $method === RequestMethod::GET->value
            ? (string) ($request->getQueryParams()['token'] ?? '')
            : (string) ($body['token'] ?? $request->getQueryParams()['token'] ?? '');

        $ctx = $this->live->resolvePublicContext($slug, $token);
        if ($ctx === null) {
            throw new UnauthorizedException('Lien d’accès au webinaire invalide ou expiré.');
        }

        $authUser = $request->getAttribute(UserEntity::class);
        $ctx['viewer_role'] = $authUser instanceof UserEntity
            ? $this->ac->roleOf($authUser, $ctx['workspace'])?->value
            : null;

        // Public registrant or user signed into another workspace: scope Doctrine's workspace filter to this Agent Live's company.
        return $this->scope->within($ctx['workspace'], function () use ($ctx, $request, $slug, $path, $method, $body, $clientIp, $token): ResponseInterface {
            try {
                if ($method === RequestMethod::GET->value && str_ends_with($path, '/live/state')) {
                    return new JsonResponse(['data' => $this->live->roomState($ctx)], headers: ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::GET->value && str_ends_with($path, '/live/deck.pdf')) {
                    $pdf = $this->live->readDeckPdf($ctx);
                    if ($pdf === null) {
                        throw new NotFoundException(param: 'slug');
                    }
                    $stream = new Stream('php://temp', 'wb+');
                    $stream->write($pdf['bytes']);
                    $stream->rewind();
                    $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $pdf['name']) ?: 'presentation.pdf';

                    return new Response($stream, StatusCode::OK, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="' . $safeName . '"',
                    'Cache-Control' => 'private, max-age=300',
                    'X-Content-Type-Options' => 'nosniff',
                    ]);
                }

                if ($method === RequestMethod::GET->value && str_ends_with($path, '/live/audio')) {
                    $key = (string) ($request->getQueryParams()['key'] ?? '');
                    $mp3 = $this->broadcast->readAudio($ctx, $key);
                    if ($mp3 === null) {
                        throw new NotFoundException(param: 'key');
                    }
                    $stream = new Stream('php://temp', 'wb+');
                    $stream->write($mp3);
                    $stream->rewind();

                    return new Response($stream, StatusCode::OK, [
                    'Content-Type' => 'audio/mpeg',
                    'Cache-Control' => 'private, max-age=3600',
                    'X-Content-Type-Options' => 'nosniff',
                    ]);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/live/sync')) {
                    $watchedDelta = isset($body['watched_delta_sec']) && is_numeric($body['watched_delta_sec']) ? (int) $body['watched_delta_sec'] : 0;
                    $currentSlide = isset($body['current_slide']) && is_numeric($body['current_slide']) ? (int) $body['current_slide'] : 0;
                    $clientPhase = is_string($body['phase'] ?? null) ? $body['phase'] : null;

                    return new JsonResponse([
                    'data' => $this->broadcast->syncState($ctx, $watchedDelta, $currentSlide, $clientPhase),
                    ], headers: ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/live/questions/answer-next')) {
                    $caller = $request->getAttribute(UserEntity::class);
                    $role = $caller instanceof UserEntity ? $this->ac->roleOf($caller, $ctx['workspace']) : null;
                    if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
                        throw new HttpException(
                            message: 'Seul un animateur ou créateur de l’espace peut déclencher une réponse Q&A en direct.',
                            statusCode: StatusCode::FORBIDDEN,
                        );
                    }
                    $qid = is_string($body['question_id'] ?? null) && trim($body['question_id']) !== '' ? trim($body['question_id']) : null;

                    return new JsonResponse([
                    'data' => $this->broadcast->answerNextQuestion($ctx, $qid),
                    ], headers: ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/upvote')) {
                    $qid = (string) $request->getAttribute('qid');

                    return new JsonResponse([
                    'data' => $this->broadcast->upvoteQuestion($ctx, $qid),
                    ], headers: ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/live/questions')) {
                    if (!$this->limiter->consume('webinar-live-events', $clientIp, self::EVENTS_PER_10MIN_IP, 600)->allowed) {
                        throw new HttpException(
                            message: 'Trop de questions envoyées. Patientez quelques instants.',
                            statusCode: StatusCode::TOO_MANY_REQUESTS,
                            errorCode: 'too_many_live_requests',
                        );
                    }
                    $q = is_string($body['question'] ?? null) ? $body['question'] : '';

                    return new JsonResponse([
                    'data' => $this->broadcast->submitQuestion($ctx, $q),
                    ], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
                }
                if ($method === RequestMethod::POST->value && str_ends_with($path, '/live/session')) {
                    // Crédit unifié: fail fast with 402 before probing/opening any upstream voice session or burning rate limits.
                    $this->voices->assertCanOpen($ctx['workspace'], null);
                    $rawSdp = is_string($body['sdp'] ?? null) ? $body['sdp'] : '';
                    // Without an offer the browser asks who speaks: Google opens at once, OpenAI waits for its WebRTC offer.
                    if (trim($rawSdp) === '' && !$this->live->usesGoogle()) {
                        return new JsonResponse(['transport' => 'webrtc'], headers: ['Cache-Control' => 'no-store']);
                    }
                    $tokenKey = hash('sha256', $token);
                    if (
                        !$this->limiter->consume('webinar-live-ip', "{$clientIp}:{$slug}", self::SESSIONS_PER_HOUR_IP, 3600)->allowed
                        || !$this->limiter->consume('webinar-live-token', $tokenKey, self::SESSIONS_PER_HOUR_TOKEN, 3600)->allowed
                    ) {
                        throw new HttpException(
                            message: 'Trop de tentatives de connexion audio en direct. Patientez quelques minutes avant de réessayer.',
                            statusCode: StatusCode::TOO_MANY_REQUESTS,
                            errorCode: 'too_many_live_sessions',
                        );
                    }
                    $session = $this->live->openFor($ctx, $rawSdp);
                    // Crédit unifié: the company of the Agent Live pays its minutes.
                    $session['voice_id'] = $this->voices->open($ctx['workspace'], null, LiveSessions::meteredModel($session), call: $session['call'] ?? null);

                    return new JsonResponse(LiveSessions::toClientPayload($session), headers: ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/live/tools')) {
                    if (!$this->limiter->consume('webinar-live-events', $clientIp, self::EVENTS_PER_10MIN_IP, 600)->allowed) {
                        throw new HttpException(
                            message: 'Trop de requêtes envoyées dans la salle en direct.',
                            statusCode: StatusCode::TOO_MANY_REQUESTS,
                            errorCode: 'too_many_live_requests',
                        );
                    }
                    $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
                    $args = is_array($body['arguments'] ?? null)
                    ? $body['arguments']
                    : (is_string($body['arguments'] ?? null) ? (json_decode($body['arguments'], true) ?: []) : []);
                    $res = $this->live->executeTool($ctx, $name, is_array($args) ? $args : []);

                    return new JsonResponse([
                    'data' => $res,
                    'output' => json_encode($res['output'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ], headers: ['Cache-Control' => 'no-store']);
                }
                if ($method === RequestMethod::POST->value && str_ends_with($path, '/live/turns')) {
                    if (!$this->limiter->consume('webinar-live-events', $clientIp, self::EVENTS_PER_10MIN_IP, 600)->allowed) {
                        throw new HttpException(
                            message: 'Trop de messages envoyés dans la salle en direct.',
                            statusCode: StatusCode::TOO_MANY_REQUESTS,
                            errorCode: 'too_many_live_requests',
                        );
                    }
                    $kind = is_string($body['kind'] ?? null) ? $body['kind'] : 'participant_q';
                    // The room writes what is said; the other kinds (the conclusion among them) are the agent tools' own record.
                    if (!in_array($kind, ['participant_q', 'presenter_a'], true)) {
                        throw new InvalidArgumentException('Type de tour live invalide.');
                    }
                    $content = is_string($body['content'] ?? null) ? $body['content'] : '';
                    $pos = isset($body['slide_position']) && is_numeric($body['slide_position']) ? (int) $body['slide_position'] : null;
                    $turn = $this->live->recordTurn($ctx, $kind, $content, $pos);
                    $replyBundle = ($kind === 'participant_q' && !empty($body['reply']))
                    ? $this->live->replyToTextQuestionWithActions($ctx, $content, $pos)
                    : ['reply' => null, 'stage_commands' => []];

                    return new JsonResponse([
                    'data' => $turn,
                    'reply' => $replyBundle['reply'],
                    'stage_commands' => $replyBundle['stage_commands'],
                    ], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/browser/start')) {
                    if (!$this->limiter->consume('webinar-live-browser', "{$clientIp}:{$slug}", self::SESSIONS_PER_HOUR_IP, 3600)->allowed) {
                        throw new HttpException(
                            message: 'Trop de démarrages du navigateur live. Patientez quelques minutes.',
                            statusCode: StatusCode::TOO_MANY_REQUESTS,
                            errorCode: 'too_many_browser_sessions',
                        );
                    }

                    return new JsonResponse(['data' => $this->live->startBrowserSession($ctx)], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/browser/close')) {
                    $sid = is_string($body['browser_session_id'] ?? null) ? $body['browser_session_id'] : null;
                    $this->live->closeBrowserSession($ctx, $sid);

                    return new JsonResponse(['closed' => true], headers: ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/component-polls/vote')) {
                    $pollKey = is_string($body['poll_key'] ?? null) ? $body['poll_key'] : '';
                    $opt = isset($body['option_index']) && is_numeric($body['option_index']) ? (int) $body['option_index'] : -1;

                    return new JsonResponse(['data' => $this->live->voteComponentPoll($ctx, $pollKey, $opt)], headers: ['Cache-Control' => 'no-store']);
                }

                if ($method === RequestMethod::POST->value && str_ends_with($path, '/vote')) {
                    $sid = (string) $request->getAttribute('sid');
                    $opt = isset($body['option_index']) && is_numeric($body['option_index']) ? (int) $body['option_index'] : -1;

                    return new JsonResponse(['data' => $this->live->votePoll($ctx, $sid, $opt)], headers: ['Cache-Control' => 'no-store']);
                }
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_live_request');
            } catch (RuntimeException $e) {
                if (str_ends_with($path, '/live/session')) {
                    throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'voice_unavailable');
                }
                $isBlocked = str_contains(mb_strtolower($e->getMessage()), 'autorisé');
                throw new HttpException(
                    message: $e->getMessage(),
                    statusCode: $isBlocked ? StatusCode::FORBIDDEN : StatusCode::BAD_GATEWAY,
                    errorCode: $isBlocked ? 'live_tool_refused' : 'live_tool_failed',
                );
            }

            return new JsonResponse(['data' => $this->live->roomState($ctx)], headers: ['Cache-Control' => 'no-store']);
        });
    }

    /** @return array<string,mixed> */
    private static function body(ServerRequestInterface $request): array
    {
        $decoded = json_decode((string) json_encode($request->getParsedBody()), true);

        return is_array($decoded) ? $decoded : [];
    }
}

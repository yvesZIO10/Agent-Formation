<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Infrastructure\LiveSessions;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Learning\Application\WebinarBroadcastService;
use Learning\Application\WebinarLiveSessions;
use Billing\Application\Services\LiveVoices;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Creator Rehearsal (`dry_run`) API for testing the AI webinar presenter privately
 * before opening registrations (Lot 10, PR 3). Restricted to `Permission::TRAINING_REQUEST`.
 */
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/state', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/deck.pdf', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/audio', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/sync', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/questions', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/questions/[uuid:qid]/upvote', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/questions/answer-next', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/session', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/tools', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/turns', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/component-polls/vote', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/browser/start', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/rehearsal/browser/close', method: RequestMethod::POST)]
class WebinarRehearsalRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WebinarLiveSessions $live,
        private WebinarBroadcastService $broadcast,
        private LiveVoices $voices,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $hostLiveMode = ($request->getQueryParams()['mode'] ?? '') === 'host';
        $ctx = $hostLiveMode
            ? $this->live->resolveHostLiveContext($workspace, $user, (string) $request->getAttribute('wid'))
            : $this->live->resolveDryRunContext($workspace, $user, (string) $request->getAttribute('wid'));
        if ($ctx === null) {
            throw new NotFoundException(param: 'wid');
        }
        $run = $request->getQueryParams()['rehearsal'] ?? null;
        if (!$hostLiveMode && is_string($run) && \Ramsey\Uuid\Uuid::isValid($run)) {
            $ctx['rehearsal_id'] = str_replace('-', '', strtolower($run));
        }
        $ctx['viewer_role'] = $this->ac->roleOf($user, $workspace)?->value;

        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        $decoded = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($decoded) ? $decoded : [];

        try {
            if ($method === RequestMethod::GET->value && str_ends_with($path, '/rehearsal/deck.pdf')) {
                $pdf = $this->live->readDeckPdf($ctx);
                if ($pdf === null) {
                    throw new NotFoundException(param: 'wid');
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

            if ($method === RequestMethod::GET->value && str_ends_with($path, '/rehearsal/audio')) {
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

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/sync')) {
                $watchedDelta = isset($body['watched_delta_sec']) && is_numeric($body['watched_delta_sec']) ? (int) $body['watched_delta_sec'] : 0;
                $currentSlide = isset($body['current_slide']) && is_numeric($body['current_slide']) ? (int) $body['current_slide'] : 0;
                $clientPhase = is_string($body['phase'] ?? null) ? $body['phase'] : null;

                return new JsonResponse([
                    'data' => $this->broadcast->syncState($ctx, $watchedDelta, $currentSlide, $clientPhase),
                ], headers: ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/questions/answer-next')) {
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

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/questions')) {
                $q = is_string($body['question'] ?? null) ? $body['question'] : '';

                return new JsonResponse([
                    'data' => $this->broadcast->submitQuestion($ctx, $q),
                ], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/session')) {
                // Crédit unifié: check balance before opening any upstream voice provider session.
                $this->voices->assertCanOpen($ctx['workspace'], $user);
                $rawSdp = is_string($body['sdp'] ?? null) ? $body['sdp'] : '';
                // Without an offer the browser asks who speaks: Google opens at once, OpenAI waits for its WebRTC offer.
                if (trim($rawSdp) === '' && !$this->live->usesGoogle()) {
                    return new JsonResponse(['transport' => 'webrtc'], headers: ['Cache-Control' => 'no-store']);
                }
                $session = $this->live->openFor($ctx, $rawSdp);
                // Crédit unifié: the company of the Agent Live pays its minutes.
                $session['voice_id'] = $this->voices->open($ctx['workspace'], $user, LiveSessions::meteredModel($session), call: $session['call'] ?? null);

                return new JsonResponse(LiveSessions::toClientPayload($session), headers: ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/tools')) {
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

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/turns')) {
                $kind = is_string($body['kind'] ?? null) ? $body['kind'] : 'participant_q';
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

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/browser/start')) {
                $overrideUrl = is_string($body['url'] ?? null) && trim($body['url']) !== '' ? trim($body['url']) : null;

                return new JsonResponse(['data' => $this->live->startBrowserSession($ctx, $overrideUrl)], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/browser/close')) {
                $sid = is_string($body['browser_session_id'] ?? null) ? $body['browser_session_id'] : null;
                $this->live->closeBrowserSession($ctx, $sid);

                return new JsonResponse(['closed' => true], headers: ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/rehearsal/component-polls/vote')) {
                $pollKey = is_string($body['poll_key'] ?? null) ? $body['poll_key'] : '';
                $opt = isset($body['option_index']) && is_numeric($body['option_index']) ? (int) $body['option_index'] : -1;

                return new JsonResponse(['data' => $this->live->voteComponentPoll($ctx, $pollKey, $opt)], headers: ['Cache-Control' => 'no-store']);
            }
        } catch (InvalidArgumentException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_rehearsal_request');
        } catch (RuntimeException $e) {
            $errCode = str_ends_with($path, '/rehearsal/session') ? 'voice_unavailable' : 'live_browser_error';
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: $errCode);
        }

        return new JsonResponse(['data' => $this->live->roomState($ctx)], headers: ['Cache-Control' => 'no-store']);
    }
}

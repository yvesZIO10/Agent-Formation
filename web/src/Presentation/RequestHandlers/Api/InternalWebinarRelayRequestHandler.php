<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Billing\Application\Services\LiveVoices;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\WebinarLiveSessions;
use Learning\Application\WebinarRelayClient;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

/**
 * Internal service-to-service callbacks used exclusively by the `webinar-relay` Docker container
 * to open ONE single OpenAI GPT-Live session per active webinar room, execute shared stage/KB tools,
 * persist live transcripts, and run async OpenAI moderation on attendee speech.
 *
 * Protected by both Nginx internal-subnet ACL (`/api/internal/`) and timing-safe shared secret
 * (`X-Webinar-Relay-Secret`). OpenAI credentials never leave PHP.
 */
#[Path('/api/internal/webinar-relay')]
#[Route(path: '/room-config', method: RequestMethod::POST)]
#[Route(path: '/session', method: RequestMethod::POST)]
#[Route(path: '/tools', method: RequestMethod::POST)]
#[Route(path: '/turn', method: RequestMethod::POST)]
#[Route(path: '/moderate', method: RequestMethod::POST)]
class InternalWebinarRelayRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private WebinarRelayClient $relay,
        private WebinarLiveSessions $live,
        private LiveVoices $voices,
        private WorkspaceScope $scope,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Internal callbacks arrive directly from the `webinar-relay` Docker container, never via an external proxy.
        if ($request->hasHeader('X-Forwarded-For') || $request->hasHeader('Forwarded')) {
            throw new HttpException(
                message: 'Accès interne refusé.',
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'forbidden_relay_request',
            );
        }

        $providedSecret = $request->getHeaderLine('X-Webinar-Relay-Secret');
        if (!$this->relay->verifySecret($providedSecret)) {
            throw new HttpException(
                message: 'Accès interne refusé.',
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'forbidden_relay_request',
            );
        }

        $path = $request->getUri()->getPath();
        $body = self::body($request);

        if (str_ends_with($path, '/moderate')) {
            $text = is_string($body['text'] ?? null) ? $body['text'] : '';

            return new JsonResponse($this->live->moderateLiveTranscript($text), headers: ['Cache-Control' => 'no-store']);
        }

        $webinarId = is_string($body['webinar_id'] ?? null) ? trim($body['webinar_id']) : '';
        $roomKey = is_string($body['room_key'] ?? null) ? trim($body['room_key']) : '';
        $isDryRun = !empty($body['is_dry_run']);
        $participantId = is_string($body['participant_id'] ?? null) && trim($body['participant_id']) !== ''
            ? trim($body['participant_id'])
            : null;

        $ctx = $this->live->resolveInternalRelayContext($webinarId, $isDryRun, $roomKey, $participantId);
        if ($ctx === null) {
            throw new NotFoundException(param: 'webinar_id');
        }

        return $this->scope->within($ctx['workspace'], function () use ($ctx, $path, $body): ResponseInterface {
            try {
                if (str_ends_with($path, '/room-config')) {
                    return new JsonResponse($this->live->roomConfigForRelay($ctx), headers: ['Cache-Control' => 'no-store']);
                }

                if (str_ends_with($path, '/session')) {
                    $this->voices->assertCanOpen($ctx['workspace'], null);
                    $rawSdp = is_string($body['sdp'] ?? null) ? $body['sdp'] : '';
                    if (trim($rawSdp) === '' || strlen($rawSdp) > 65536) {
                        throw new InvalidArgumentException('Offre SDP WebRTC invalide.');
                    }
                    $sdp = str_ends_with($rawSdp, "\n") ? $rawSdp : ($rawSdp . "\r\n");

                    $session = $this->live->openSharedBroadcastSession($ctx, $sdp);
                    // Crédit unifié: the one voice of the room, paid by the minute by the company; the relay signals.
                    $session['voice_id'] = $this->voices->open($ctx['workspace'], null, $session['model'], call: $session['call'] ?? null);

                    return new JsonResponse($session, headers: ['Cache-Control' => 'no-store']);
                }

                if (str_ends_with($path, '/tools')) {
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

                if (str_ends_with($path, '/turn')) {
                    $kind = is_string($body['kind'] ?? null) ? $body['kind'] : 'presenter_a';
                    $content = is_string($body['content'] ?? null) ? $body['content'] : '';
                    $slidePos = isset($body['slide_position']) && is_numeric($body['slide_position']) ? (int) $body['slide_position'] : null;
                    $author = is_string($body['author_name'] ?? null) && trim($body['author_name']) !== ''
                    ? trim($body['author_name'])
                    : null;
                    if ($author !== null && $kind === 'participant_q') {
                        $ctx['participant_name'] = $author;
                    }
                    $turn = $this->live->recordTurn($ctx, $kind, $content, $slidePos);

                    return new JsonResponse(['data' => $turn], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
                }
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_relay_request');
            } catch (RuntimeException $e) {
                return new JsonResponse([
                'error' => $e->getMessage(),
                'room_config' => $this->live->roomConfigForRelay($ctx),
                ], StatusCode::SERVICE_UNAVAILABLE, ['Cache-Control' => 'no-store']);
            }

            throw new NotFoundException(param: 'path');
        });
    }

    /** @return array<string,mixed> */
    private static function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }
        $decoded = json_decode((string) $request->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }
}

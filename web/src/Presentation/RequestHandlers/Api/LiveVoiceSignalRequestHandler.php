<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Billing\Application\Services\LiveVoices;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Domain\Entities\UserEntity;

/**
 * Crédit unifié, PR 3d: a live voice signals each minute, and when it hangs up (`end`). No sign-in required for
 * anonymous public Agent Live visitors; for authenticated calls (`live_voice.user_id IS NOT NULL`), the caller
 * must match the authenticated owner of the call. 402 when the company's credit is used up: the screen hangs up.
 */
#[Path('/api/voice')]
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/[uuid:vid]', method: RequestMethod::POST)]
class LiveVoiceSignalRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    private const SIGNALS_PER_10MIN_IP = 180;
    private const SIGNALS_PER_10MIN_VOICE = 60;

    public function __construct(
        private LiveVoices $voices,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $vid = (string) $request->getAttribute('vid');
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        $clientIp = is_string($ip) && $ip !== '' ? $ip : 'unknown';

        $trustedRelay = $this->isTrustedRelay($request);
        if (!$trustedRelay) {
            $ipDecision = $this->limiter->consume('live-voice-signal-ip', $clientIp, self::SIGNALS_PER_10MIN_IP, 600);
            if (!$ipDecision->allowed) {
                return new JsonResponse(
                    ['code' => 'too_many_requests', 'message' => 'Too many voice signals.'],
                    StatusCode::TOO_MANY_REQUESTS,
                    ['Retry-After' => (string) max(1, $ipDecision->retryAfter)],
                );
            }
        }
        $vidDecision = $this->limiter->consume('live-voice-signal-vid', $vid, self::SIGNALS_PER_10MIN_VOICE, 600);
        if (!$vidDecision->allowed) {
            return new JsonResponse(
                ['code' => 'too_many_requests', 'message' => 'Too many signals for this voice session.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $vidDecision->retryAfter)],
            );
        }

        $body = (array) $request->getParsedBody();
        $caller = $request->getAttribute(UserEntity::class);
        $ended = $this->voices->signal(
            $vid,
            filter_var($body['end'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $caller instanceof UserEntity ? $caller : null,
        );

        return (new JsonResponse(['ok' => true, 'ended' => $ended]))
            ->withHeader('Cache-Control', 'no-store, private');
    }

    private function isTrustedRelay(ServerRequestInterface $request): bool
    {
        if ($request->getHeaderLine('X-Forwarded-For') !== '' || $request->getHeaderLine('Forwarded') !== '') {
            return false;
        }
        $expected = trim((string) env('WEBINAR_RELAY_SECRET', ''));
        $provided = trim($request->getHeaderLine('X-Webinar-Relay-Secret'));

        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Ai\Application\Voice\Voices;
use Ai\Application\Voice\VoiceUnavailable;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The voice-over providers for the back office: which can speak, with which
 * voices (GET), and the same lines read by one of them (POST /sample) so the
 * administrator chooses by ear. Never a key: only whether it is set.
 */
#[Route(path: '/voices', method: RequestMethod::GET)]
#[Route(path: '/voices/sample', method: RequestMethod::POST)]
class VoicesApi extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private Voices $voices)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === RequestMethod::GET->value) {
            $current = $this->voices->current()->key();
            $list = [];
            foreach ($this->voices->all() as $key => $provider) {
                $configured = $provider->isConfigured();
                $list[] = [
                    'key' => $key,
                    'name' => $provider->name(),
                    'configured' => $configured,
                    'current' => $key === $current,
                    'default_voice' => $provider->defaultVoice(),
                    'voices' => $configured ? $provider->voices() : [],
                ];
            }

            return new JsonResponse(['data' => $list, 'sample' => Voices::SAMPLE]);
        }

        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $provider = $this->voices->get(is_array($body) ? (string) ($body['provider'] ?? '') : '');
        $voice = is_array($body) && is_string($body['voice'] ?? null) && $body['voice'] !== '' ? $body['voice'] : null;
        if ($provider === null) {
            throw new HttpException(message: 'Unknown provider.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'unknown_provider');
        }
        if (!$provider->isConfigured()) {
            throw new HttpException(message: 'This provider has no key or address yet.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'provider_not_configured');
        }
        try {
            $speech = $provider->synthesize(Voices::SAMPLE, $voice);
        } catch (VoiceUnavailable $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::BAD_GATEWAY, errorCode: 'voice_unavailable');
        }

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($speech->wav);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

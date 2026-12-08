<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Billing\Application\Services\LiveVoices;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Crédit unifié, PR 3d: a live voice signals each minute, and when it hangs up (`end`). No sign-in: the visitor of an
 * Agent Live has none, and the call's id, given only to the screen that opened it, is its secret. 402 when the
 * company's credit is used up: the screen hangs up.
 */
#[Path('/api/voice')]
#[Route(path: '/[uuid:vid]', method: RequestMethod::POST)]
class LiveVoiceSignalRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(private LiveVoices $voices)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $ended = $this->voices->signal(
            (string) $request->getAttribute('vid'),
            filter_var($body['end'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );

        return (new JsonResponse(['ok' => true, 'ended' => $ended]))
            ->withHeader('Cache-Control', 'no-store, private');
    }
}

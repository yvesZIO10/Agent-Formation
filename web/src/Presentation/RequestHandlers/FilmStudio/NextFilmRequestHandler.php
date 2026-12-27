<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\FilmStudio;

use Agent\Application\FilmColorExports;
use Agent\Application\FilmJobs;
use Agent\Infrastructure\FilmStudioHeartbeat;
use Option\Infrastructure\OptionResolver;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The oldest film asked, taken by this studio; 204 when there is none.
 *
 * With it, the key the studio works with: the one of the administration (Settings → Claude), the same as the
 * conversation's (decided on 10/12: one field). A studio that holds a key of its own (.env.film) uses that one instead.
 * With no key at all it is given nothing: the film waits, its try is not spent, and Statut says what is missing.
 */
#[Route(path: '/jobs/next', method: RequestMethod::POST)]
class NextFilmRequestHandler extends FilmStudioApi implements RequestHandlerInterface
{
    public function __construct(
        private FilmColorExports $colors,
        private FilmJobs $films,
        private FilmStudioHeartbeat $heartbeat,
        private OptionResolver $options,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Read as the other calls of the studio are: these routes have no body parser.
        $body = json_decode(substr((string) $request->getBody(), 0, 1000), true);
        // A studio of before this field always held its own key: it stopped without one.
        $own = !is_array($body) || ($body['own_key'] ?? true) !== false;
        $this->heartbeat->holdsKey($own);
        $key = $this->options->resolve('option.anthropic.api_key');
        $key = is_string($key) ? trim($key) : '';
        $job = $key === '' && !$own ? null : $this->films->next(is_array($body) && ($body['scenarios_only'] ?? false) === true);

        if ($job === null && ($body['rgb'] ?? false) === true && ($rgb = $this->colors->next()) !== null) {
            return new JsonResponse($rgb);
        }

        return $job === null
            ? new EmptyResponse(StatusCode::NO_CONTENT)
            : new JsonResponse($job + ['api_key' => $key === '' ? null : $key]);
    }
}

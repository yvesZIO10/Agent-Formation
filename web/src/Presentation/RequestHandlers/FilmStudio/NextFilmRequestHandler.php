<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\FilmStudio;

use Agent\Application\FilmJobs;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The oldest film asked, taken by this studio; 204 when there is none. */
#[Route(path: '/jobs/next', method: RequestMethod::POST)]
class NextFilmRequestHandler extends FilmStudioApi implements RequestHandlerInterface
{
    public function __construct(private FilmJobs $films)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $job = $this->films->next();

        return $job === null ? new EmptyResponse(StatusCode::NO_CONTENT) : new JsonResponse($job);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\MediaWorker;

use Agent\Application\MediaJobs;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Learning\Application\CourseVideos;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The oldest video waiting to be prepared, taken by this worker; 204 when there is none. */
#[Route(path: '/jobs/next', method: RequestMethod::POST)]
class NextJobRequestHandler extends MediaWorkerApi implements RequestHandlerInterface
{
    public function __construct(private MediaJobs $jobs, private CourseVideos $videos)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // The videos of the agent first, then the videos sent for the courses.
        $job = $this->jobs->next() ?? $this->videos->next();

        return $job === null ? new EmptyResponse(StatusCode::NO_CONTENT) : new JsonResponse($job);
    }
}

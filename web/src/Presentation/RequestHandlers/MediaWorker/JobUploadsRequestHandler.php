<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\MediaWorker;

use Agent\Application\MediaJobs;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Links to write what the worker made of a video: playlists, segments, images, under its prefix only. */
#[Route(path: '/jobs/[uuid:id]/uploads', method: RequestMethod::POST)]
class JobUploadsRequestHandler extends MediaWorkerApi implements RequestHandlerInterface
{
    public function __construct(private MediaJobs $jobs)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->job($this->jobs, $request);
        try {
            return new JsonResponse(['urls' => $this->jobs->uploads($asset, $this->payload($request)['files'] ?? null)]);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_files');
        }
    }
}

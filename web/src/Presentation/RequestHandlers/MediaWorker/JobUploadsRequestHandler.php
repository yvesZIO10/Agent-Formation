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
use Learning\Application\Certificates;
use Learning\Application\CourseVideos;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Links to write what the worker made of a video: playlists, segments, images, under its prefix only. */
#[Route(path: '/jobs/[uuid:id]/uploads', method: RequestMethod::POST)]
class JobUploadsRequestHandler extends MediaWorkerApi implements RequestHandlerInterface
{
    public function __construct(private MediaJobs $jobs, private CourseVideos $videos, private Certificates $certificates)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $video = $this->jobs->find((string) $request->getAttribute('id')) === null ? $this->courseVideo($this->videos, $request) : null;
        $certificate = $video === null && $this->jobs->find((string) $request->getAttribute('id')) === null ? $this->certificates->job((string) $request->getAttribute('id')) : null;
        try {
            if ($certificate !== null) {
                return new JsonResponse(['urls' => $this->certificates->uploads($certificate, $this->payload($request)['files'] ?? null)]);
            }
            if ($video !== null) {
                return new JsonResponse(['urls' => $this->videos->uploads($video, $this->payload($request)['files'] ?? null)]);
            }
            $asset = $this->job($this->jobs, $request);

            return new JsonResponse(['urls' => $this->jobs->uploads($asset, $this->payload($request)['files'] ?? null)]);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_files');
        }
    }
}

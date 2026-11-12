<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\MediaWorker;

use Agent\Application\MediaJobs;
use Agent\Domain\Entities\MediaAssetEntity;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Middlewares\MediaWorkerMiddleware;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Learning\Application\CourseVideos;
use Learning\Domain\Entities\CourseFileEntity;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The media worker of the platform, which makes the encrypted HLS of a video.
 * Not for workstations nor people: its own token, and a 404 for anyone else.
 */
#[Middleware(ExceptionMiddleware::class)]
#[Middleware(SecurityHeadersMiddleware::class)]
#[Middleware(MediaWorkerMiddleware::class)]
#[Path('/api/media-worker')]
abstract class MediaWorkerApi
{
    private const MAX_JSON_BYTES = 1024 * 1024;

    /** @return array<string,mixed> */
    protected function payload(ServerRequestInterface $request): array
    {
        $text = (string) $request->getBody();
        $data = strlen($text) > self::MAX_JSON_BYTES ? null : json_decode($text, true);

        return is_array($data) ? $data : [];
    }

    protected function job(MediaJobs $jobs, ServerRequestInterface $request): MediaAssetEntity
    {
        return $jobs->find((string) $request->getAttribute('id')) ?? throw new NotFoundException(param: 'id');
    }

    /** A video of a course being prepared (lot 6), when the id is not one of a video of the agent. */
    protected function courseVideo(CourseVideos $videos, ServerRequestInterface $request): ?CourseFileEntity
    {
        return $videos->find((string) $request->getAttribute('id'));
    }
}

<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Agent\Infrastructure\MediaWorkerHeartbeat;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

/**
 * The media worker of the platform, and nobody else: the token of .env.media,
 * compared in constant time, and never through a proxy, which would mean the
 * call came from outside. A worker serves every company: the filter steps
 * aside, and each handler reads only the video of the job it names.
 * A refusal is a 404: the route does not exist for anyone else. Each call it
 * makes is its sign of life in Statut.
 */
final class MediaWorkerMiddleware implements MiddlewareInterface
{
    public function __construct(private WorkspaceScope $scope, private MediaWorkerHeartbeat $heartbeat)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $expected = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN') ?: ''));
        $given = preg_match('/\ABearer[ \t]+(\S+)\z/D', $request->getHeaderLine('Authorization'), $m) === 1 ? $m[1] : '';
        if (
            strlen($expected) < 32
            || !hash_equals($expected, $given)
            || $request->getHeaderLine('X-Forwarded-For') !== ''
            || $request->getHeaderLine('Forwarded') !== ''
        ) {
            throw new NotFoundException();
        }
        $this->heartbeat->beat();
        $this->scope->disable();

        return $handler->handle($request);
    }
}

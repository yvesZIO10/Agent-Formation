<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Agent\Infrastructure\FilmStudioHeartbeat;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

/**
 * The film studio of the platform (film-studio/), and nobody else: its own token (.env.film), which opens nothing
 * of the media worker, compared in constant time, and never through a proxy. A studio serves every company: the
 * filter steps aside, and each handler reads only the film of the job it names. A refusal is a 404.
 */
final class FilmStudioMiddleware implements MiddlewareInterface
{
    public function __construct(
        private WorkspaceScope $scope,
        private FilmStudioHeartbeat $heartbeat,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $expected = trim((string) ($_ENV['FILM_STUDIO_TOKEN'] ?? getenv('FILM_STUDIO_TOKEN') ?: ''));
        $given = preg_match('/\ABearer[ \t]+(\S+)\z/D', $request->getHeaderLine('Authorization'), $m) === 1 ? $m[1] : '';
        if (
            strlen($expected) < 32
            || !hash_equals($expected, $given)
            || $request->getHeaderLine('X-Forwarded-For') !== ''
            || $request->getHeaderLine('Forwarded') !== ''
        ) {
            throw new NotFoundException();
        }
        $this->scope->disable();
        $this->heartbeat->beat();

        return $handler->handle($request);
    }
}

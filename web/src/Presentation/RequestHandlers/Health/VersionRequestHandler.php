<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health/version', method: RequestMethod::GET)]
final class VersionRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        #[Inject('version')]
        private string $version,
        #[Inject('build.sha')]
        private string $buildSha,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse(
            [
                'product' => 'Agent-Formation',
                'version' => $this->version,
                'sha' => $this->buildSha,
            ],
            headers: ['Cache-Control' => 'no-store']
        );
    }
}

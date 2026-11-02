<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health/live', method: RequestMethod::GET)]
final class LivenessRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse(
            ['status' => 'alive'],
            headers: ['Cache-Control' => 'no-store']
        );
    }
}

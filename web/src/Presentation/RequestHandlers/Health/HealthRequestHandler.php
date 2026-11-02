<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Overall health for monitoring and humans: liveness plus every readiness
 * component. 200 when everything is fine, 503 otherwise, JSON per component,
 * nothing sensitive (no version, path, host or raw error).
 */
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health', method: RequestMethod::GET)]
#[Route(path: '/healthz', method: RequestMethod::GET)]
final class HealthRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private ReadinessRequestHandler $readiness,
    ) {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter) the request is imposed by the PSR-15 interface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $checks = ['live' => true, ...$this->readiness->checks()];
        $healthy = !in_array(false, $checks, true);

        return new JsonResponse(
            [
                'status' => $healthy ? 'healthy' : 'degraded',
                'checks' => $checks,
            ],
            $healthy ? StatusCode::OK : StatusCode::SERVICE_UNAVAILABLE,
            [
                'Cache-Control' => 'no-store',
                ...($healthy ? [] : ['Retry-After' => '10']),
            ]
        );
    }
}

<?php

declare(strict_types=1);

namespace Presentation;

use Easy\Http\Server\DispatcherInterface;
use Easy\Http\Server\Exceptions\DispatcherExceptionInterface;
use Easy\Http\Server\Exceptions\MethodNotAllowedExceptionInterface;
use Easy\Http\Server\Exceptions\RouteNotFoundExceptionInterface;
use Easy\Http\Server\RouteInterface;
use Easy\HttpServerHandler\HttpServerHandler;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Performance\PerformanceRecorder;

class ServerRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private DispatcherInterface $dispatcher,
        private PerformanceRecorder $performance,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws DispatcherExceptionInterface
     * @throws MethodNotAllowedExceptionInterface
     * @throws RouteNotFoundExceptionInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $route = $this->performance->measure(
            'http.route',
            fn() => $this->route($request),
            [
                'method' => $request->getMethod(),
                'route' => PerformanceRecorder::normalizeRoute($request->getUri()->getPath()),
            ],
        );

        foreach ($route->getParams() as $param) {
            $request = $request->withAttribute(
                $param->getKey(),
                $param->getValue()
            );
        }

        $request = $request
            ->withAttribute(RouteInterface::class, $route)
            ->withAttribute(
                RequestHandlerInterface::class,
                $route->getRequestHandler()
            );

        $handler = new HttpServerHandler(
            $route->getRequestHandler(),
            ...$route->getMiddlewares()
        );

        return $this->performance->measure(
            'http.pipeline',
            fn() => $handler->handle($request),
            [
                'method' => $request->getMethod(),
                'route' => PerformanceRecorder::normalizeRoute($request->getUri()->getPath()),
                'handler' => $route->getRequestHandler()::class,
            ],
        );
    }

    /** HEAD is GET without a body (RFC 9110); mail link scanners send it. */
    private function route(ServerRequestInterface $request): RouteInterface
    {
        try {
            return $this->dispatcher->dispatch($request);
        } catch (MethodNotAllowedExceptionInterface $th) {
            if ($request->getMethod() !== 'HEAD') {
                throw $th;
            }

            return $this->dispatcher->dispatch($request->withMethod('GET'));
        }
    }
}

<?php

declare(strict_types=1);

namespace Presentation;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Http\Server\DispatcherInterface;
use Easy\Http\Server\Exceptions\DispatcherExceptionInterface;
use Easy\Http\Server\Exceptions\MethodNotAllowedExceptionInterface;
use Easy\Http\Server\Exceptions\RouteNotFoundExceptionInterface;
use Easy\Http\Server\RouteInterface;
use Easy\HttpServerHandler\HttpServerHandler;
use Presentation\RequestHandlers\NotFoundRequestHandler;
use Presentation\Response\JsonResponse;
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
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // No route means no middleware either, so nothing else can answer.
        try {
            $route = $this->performance->measure(
                'http.route',
                fn() => $this->route($request),
                [
                    'method' => $request->getMethod(),
                    'route' => PerformanceRecorder::normalizeRoute($request->getUri()->getPath()),
                ],
            );
        } catch (RouteNotFoundExceptionInterface | MethodNotAllowedExceptionInterface) {
            return $this->hasRoute($request)
                ? new JsonResponse(['message' => function_exists('__') ? __('Method not allowed') : 'Méthode non autorisée'], StatusCode::METHOD_NOT_ALLOWED)
                : new JsonResponse(['message' => function_exists('__') ? __('Not found') : 'Ressource introuvable'], StatusCode::NOT_FOUND);
        }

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

    /**
     * NotFoundRequestHandler answers GET on every path, so the router calls
     * any other method on an unknown path "not allowed" too.
     */
    private function hasRoute(ServerRequestInterface $request): bool
    {
        foreach (RequestMethod::cases() as $method) {
            try {
                $route = $this->dispatcher->dispatch($request->withMethod($method->value));
            } catch (RouteNotFoundExceptionInterface | MethodNotAllowedExceptionInterface) {
                continue;
            }

            if (!$route->getRequestHandler() instanceof NotFoundRequestHandler) {
                return true;
            }
        }

        return false;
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

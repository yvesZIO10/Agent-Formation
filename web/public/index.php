<?php

declare(strict_types=1);

use Easy\Http\ResponseEmitter\EmitterInterface;
use Laminas\Diactoros\ServerRequestFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Conversation\Infrastructure\AfterResponse;
use Presentation\ServerRequestHandler;
use Psr\Container\NotFoundExceptionInterface;
use Shared\Infrastructure\Persistence\ResponsePersistenceFinalizer;
use Shared\Infrastructure\Performance\PerformanceRecorder;

// Application start timestamp
define('APP_START', microtime(true));
$performanceStartedAt = hrtime(true);

/** @var ContainerInterface $container */
$container = include __DIR__ . '/../bootstrap/app.php';

/** @var ServerRequestHandler $handler */
$handler = $container->get(ServerRequestHandler::class);

/**
 * A server request captured from global PHP variables
 * @var ServerRequestInterface $request
 */
$request = ServerRequestFactory::fromGlobals(cookies: $_COOKIE);

/** @var ResponseInterface $response */
$response = $handler->handle($request);

try {
    $response = $container
        ->get(ResponsePersistenceFinalizer::class)
        ->finalize($response, $request);
} catch (NotFoundExceptionInterface) {
    // Database-less installation requests have no unit of work to finalize.
}

/** @var EmitterInterface $emitter */
$emitter = $container->get(EmitterInterface::class);

$container->get(PerformanceRecorder::class)->recordRequest(
    PerformanceRecorder::elapsedMilliseconds($performanceStartedAt),
    [
        'method' => $request->getMethod(),
        'route' => PerformanceRecorder::normalizeRoute($request->getUri()->getPath()),
        'status' => $response->getStatusCode(),
    ],
);

// The response is emitted only after persistence has succeeded or has been
// explicitly discarded.
$emitter->emit($response);

// A turn of Claude goes on once its answer is sent (Conversation\Infrastructure\AfterResponse).
$container->get(AfterResponse::class)->run();

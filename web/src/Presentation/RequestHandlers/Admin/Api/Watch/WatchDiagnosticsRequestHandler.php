<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\Services\WatchDiagnosticsService;

#[Route(path: '/diagnostics', method: RequestMethod::GET)]
final class WatchDiagnosticsRequestHandler extends WatchOperationsApi implements RequestHandlerInterface
{
    public function __construct(private WatchDiagnosticsService $diagnostics)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== RequestMethod::GET->value) {
            return new JsonResponse(
                ['error_code' => 'method_not_allowed'],
                StatusCode::METHOD_NOT_ALLOWED,
            );
        }

        return new JsonResponse($this->diagnostics->summary());
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Path('/progression')]
#[Route(path: '/', method: RequestMethod::GET, priority: Priority::HIGH)]
#[Route(path: '/', method: RequestMethod::POST, priority: Priority::HIGH)]
#[Route(path: '/', method: RequestMethod::PATCH, priority: Priority::HIGH)]
#[Route(path: '/', method: RequestMethod::PUT, priority: Priority::HIGH)]
#[Route(path: '/', method: RequestMethod::DELETE, priority: Priority::HIGH)]
#[Route(path: '/[*:path]', method: RequestMethod::GET, priority: Priority::HIGH)]
#[Route(path: '/[*:path]', method: RequestMethod::POST, priority: Priority::HIGH)]
#[Route(path: '/[*:path]', method: RequestMethod::PATCH, priority: Priority::HIGH)]
#[Route(path: '/[*:path]', method: RequestMethod::PUT, priority: Priority::HIGH)]
#[Route(path: '/[*:path]', method: RequestMethod::DELETE, priority: Priority::HIGH)]
class ProgressionLegacyEndpointRequestHandler extends Api implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse([
            'object' => 'coach_legacy_endpoint_removed',
            'message' => __('This learning path has been replaced by Coach.'),
        ], StatusCode::GONE);
    }
}

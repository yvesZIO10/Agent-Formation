<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Learning\Application\ComposioConnector;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** This month's calls to the connected apps, company by company, ours next to Composio's count (05/12). */
#[Route(path: '/composio/usage', method: RequestMethod::GET)]
class ComposioUsageRequestHandler extends OptionsApi implements RequestHandlerInterface
{
    public function __construct(
        private ComposioConnector $composio,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse(['data' => $this->composio->platformUsage()], headers: ['Cache-Control' => 'no-store']);
    }
}

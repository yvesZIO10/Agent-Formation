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

/**
 * Live connectivity test for the platform Composio API key from `/admin/settings/composio`.
 */
#[Route(path: '/composio/test', method: RequestMethod::POST)]
class TestComposioOptionRequestHandler extends OptionsApi implements RequestHandlerInterface
{
    public function __construct(
        private ComposioConnector $composio,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse(['data' => $this->composio->testConnection()], headers: ['Cache-Control' => 'no-store']);
    }
}

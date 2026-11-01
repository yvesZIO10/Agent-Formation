<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Ai\Application\Services\ProviderAlerts;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** An admin topped a provider account up: its alert is cleared (t23). */
#[Route(path: '/provider-alerts/[fal|openrouter|anthropic|openai|elevenlabs:provider]', method: RequestMethod::DELETE)]
class ProviderAlertsRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private ProviderAlerts $alerts)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->alerts->recharged((string) $request->getAttribute('provider'));
        return new EmptyResponse();
    }
}

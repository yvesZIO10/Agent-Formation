<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Mcp\Application\Commands\ProbeServerCommand;
use Mcp\Infrastructure\Sync\ProbeReport;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * Check a server before it is saved: reachable, speaking MCP, and how it
 * signs in. Contacts only public addresses, through the guarded client;
 * stores nothing.
 */
#[Route(path: '/probe', method: RequestMethod::POST, priority: Priority::HIGH)]
class ProbeConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'server_url' => 'required|string|max:2048',
            'headers' => 'nullable|array',
        ]);

        $payload = (object) $request->getParsedBody();
        $cmd = new ProbeServerCommand((string) $payload->server_url);

        if (property_exists($payload, 'headers') && $payload->headers) {
            $headers = array_filter(
                json_decode(json_encode($payload->headers), true) ?: [],
                static fn (mixed $value, mixed $name): bool => is_string($name) && is_string($value) && $value !== '',
                ARRAY_FILTER_USE_BOTH
            );

            $cmd->setHeaders($headers);
        }

        /** @var ProbeReport $report */
        $report = $this->dispatcher->dispatch($cmd);

        return new JsonResponse($report);
    }
}

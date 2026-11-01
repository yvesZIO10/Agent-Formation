<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\CreateConnectorCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Infrastructure\Sync\ToolPreviewer;
use Presentation\Resources\Admin\Api\ConnectorResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

/**
 * Add a connector to the catalogue. Workspaces add their own from the app.
 */
#[Route(path: '/', method: RequestMethod::POST)]
class CreateConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    use ConnectorPayload;

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ToolPreviewer $previewer,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:64',
            'slug' => 'required|string|max:64',
            'server_url' => 'required|string|max:2048',
        ] + self::RULES);

        $payload = (object) $request->getParsedBody();

        $cmd = new CreateConnectorCommand((string) $payload->name, (string) $payload->server_url);
        $cmd->setSlug((string) $payload->slug);
        $this->apply($cmd, $payload);

        try {
            /** @var ConnectorEntity $connector */
            $connector = $this->dispatcher->dispatch($cmd);
        } catch (CategoryNotFoundException | CryptoException $th) {
            $this->refuse($th);
        }

        // New, or its server, sign-in or headers changed: read its tools
        // again, so the listing does not show another server's.
        if ($connector->isToolPreviewStale()) {
            $this->previewer->refresh($connector);
        }

        return new JsonResponse(new ConnectorResource($connector), StatusCode::CREATED);
    }
}

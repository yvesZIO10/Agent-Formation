<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\UpdateConnectorCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Infrastructure\Sync\ToolPreviewer;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\ConnectorResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

/**
 * Change a connector. A plugin's connector only takes its switch, OAuth
 * client, shared header values and tool limit -- see
 * UpdateConnectorCommandHandler.
 */
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateConnectorRequestHandler extends ConnectorsApi implements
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
        $this->validator->validateRequest($request, self::RULES);

        $payload = (object) $request->getParsedBody();
        $cmd = new UpdateConnectorCommand($request->getAttribute('id'));
        $this->apply($cmd, $payload);

        try {
            /** @var ConnectorEntity $connector */
            $connector = $this->dispatcher->dispatch($cmd);
        } catch (ConnectorNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        } catch (CategoryNotFoundException | CryptoException $th) {
            $this->refuse($th);
        }

        // New, or its server, sign-in or headers changed: read its tools
        // again, so the listing does not show another server's.
        if ($connector->isToolPreviewStale()) {
            $this->previewer->refresh($connector);
        }

        return new JsonResponse(new ConnectorResource($connector, ['workspace']));
    }
}

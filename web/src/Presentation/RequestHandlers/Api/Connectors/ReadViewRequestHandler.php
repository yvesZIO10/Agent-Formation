<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Ai\Infrastructure\Services\Tools\CallException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Mcp\Infrastructure\Views\InterfaceLoader;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Everything the chat needs to draw one connector interface: the server's
 * HTML and what it may reach, and the call it shows -- its arguments and
 * its result as the server sent them.
 */
#[Route(path: '/views/[uuid:id]', method: RequestMethod::GET)]
class ReadViewRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
        private InterfaceLoader $loader,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $view = $this->ac->view($request->getAttribute('id'), $ws, $user);
        $connection = $view->getConnection();
        $connector = $connection->getConnector();
        $tool = $view->findTool();

        try {
            $document = $this->loader->load($connection, (string) $view->getUiResourceUri()->value);
        } catch (CallException $th) {
            throw new HttpException('The connector could not load this interface.', StatusCode::BAD_GATEWAY, previous: $th);
        }

        return new JsonResponse([
            'object' => 'connector_view',
            'id' => $view->getId(),
            'connector' => [
                'id' => $connector->getId(),
                'name' => $connector->getName(),
                'icon_url' => $connector->getIconUrl(),
            ],
            'tool' => [
                'name' => $view->getRemoteName(),
                'title' => $tool?->getTitle(),
                'description' => $tool?->getDescription(),
                'input_schema' => $tool?->getInputSchema()->orEmptyObject() ?? (object) [],
            ],
            'resource' => $document,
            'input' => $view->getArguments(),
            'result' => $view->getResult(),
        ]);
    }
}

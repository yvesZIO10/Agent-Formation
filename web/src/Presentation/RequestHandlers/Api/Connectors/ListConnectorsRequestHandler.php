<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Every connector the member can see, by name: the catalogue connectors
 * the plan allows, the servers the workspace added, and any other the
 * member is still connected to. Not paged -- the catalogue is curated and
 * custom connectors are capped by the plan.
 */
#[Route(path: '/', method: RequestMethod::GET)]
class ListConnectorsRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
        private ConnectorPolicy $policy,
        private ConnectorRepositoryInterface $connectors,
        private ConnectionRepositoryInterface $connections,
        private ConnectorPresenter $presenter,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessAvailable($ws);

        /** @var array<string,ConnectionEntity> $mine */
        $mine = [];

        foreach ($this->connections->filterByWorkspace($ws)->filterByUser($user) as $connection) {
            $mine[(string) $connection->getConnector()->getId()->getValue()] = $connection;
        }

        /** @var list<ConnectorEntity> $visible */
        $visible = [];

        foreach ($this->connectors->filterByScope(ConnectorScope::CATALOGUE) as $connector) {
            $id = (string) $connector->getId()->getValue();

            if (isset($mine[$id]) || $this->policy->allows($ws, $connector)) {
                $visible[] = $connector;
            }
        }

        $custom = $this->connectors
            ->filterByScope(ConnectorScope::WORKSPACE)
            ->filterByWorkspace($ws);

        foreach ($custom as $connector) {
            $visible[] = $connector;
        }

        usort(
            $visible,
            static fn(ConnectorEntity $a, ConnectorEntity $b): int
                => strnatcasecmp((string) $a->getName()->value, (string) $b->getName()->value)
        );

        $res = new ListResource();

        foreach ($visible as $connector) {
            $res->pushData($this->presenter->present(
                $connector,
                $ws,
                $user,
                connection: $mine[(string) $connector->getId()->getValue()] ?? null
            ));
        }

        return new JsonResponse($res);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Http\Message\StatusCode;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Entities\ViewEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\Exceptions\ViewNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\Repositories\ViewRepositoryInterface;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a workspace member may see and do with connectors.
 *
 * A member sees the catalogue connectors their plan allows, the servers
 * their workspace added, and anything they are still connected to -- so a
 * connector a plan no longer allows can at least be disconnected.
 *
 * Any member may add a server to the workspace. Only the member who added
 * it, or the workspace owner, may change or remove it: every member's
 * connection depends on it.
 */
class ConnectorAccessControl
{
    public function __construct(
        private ConnectorRepositoryInterface $connectors,
        private ConnectionRepositoryInterface $connections,
        private ConnectorPolicy $policy,
        private ViewRepositoryInterface $views,
    ) {}

    /**
     * Connectors are switched on for the site and included in the plan.
     * The user's own opt-out is not checked: it only keeps them out of
     * chats, and the settings page is where it is explained.
     *
     * @throws NotFoundException
     */
    public function denyUnlessAvailable(WorkspaceEntity $ws): void
    {
        if (!$this->policy->isAvailable($ws)) {
            throw new NotFoundException();
        }
    }

    /**
     * A connector the member can see.
     *
     * @throws NotFoundException
     */
    public function connector(
        string $id,
        WorkspaceEntity $ws,
        UserEntity $user
    ): ConnectorEntity {
        try {
            $connector = $this->connectors->ofId(new Id($id));
        } catch (ConnectorNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (!$this->isVisible($connector, $ws, $user)) {
            throw new NotFoundException(param: 'id');
        }

        return $connector;
    }

    public function isVisible(
        ConnectorEntity $connector,
        WorkspaceEntity $ws,
        UserEntity $user
    ): bool {
        if (!$connector->isCatalogue()) {
            $owner = $connector->getWorkspace();

            return $owner !== null && $owner->getId()->equals($ws->getId());
        }

        return $this->policy->allows($ws, $connector)
            || $this->connection($connector, $ws, $user) !== null;
    }

    public function connection(
        ConnectorEntity $connector,
        WorkspaceEntity $ws,
        UserEntity $user
    ): ?ConnectionEntity {
        return $this->connections->ofUser($connector, $ws, $user);
    }

    /**
     * The member's own connection to a connector they can see.
     *
     * @throws NotFoundException They are not connected to it.
     */
    public function ownConnection(
        string $id,
        WorkspaceEntity $ws,
        UserEntity $user
    ): ConnectionEntity {
        $connector = $this->connector($id, $ws, $user);
        $connection = $this->connection($connector, $ws, $user);

        if ($connection === null) {
            throw new NotFoundException('You are not connected to this connector.', 'id');
        }

        return $connection;
    }

    /**
     * One of the member's own connections, by its id, in this workspace.
     *
     * @throws NotFoundException
     */
    public function connectionOfId(
        string $id,
        WorkspaceEntity $ws,
        UserEntity $user
    ): ConnectionEntity {
        try {
            $connection = $this->connections->ofId(new Id($id));
        } catch (ConnectionNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (
            !$connection->getUser()->getId()->equals($user->getId())
            || !$connection->getWorkspace()->getId()->equals($ws->getId())
        ) {
            throw new NotFoundException(param: 'id');
        }

        return $connection;
    }

    /**
     * A connector interface in one of the member's own chats, while it can
     * still be used: interfaces shown, connectors available to the member,
     * and the connection that made it still ready and allowed.
     *
     * Anything else is "not found", so an id reveals nothing about a view
     * that is not the member's.
     *
     * @throws NotFoundException
     */
    public function view(
        string $id,
        WorkspaceEntity $ws,
        UserEntity $user
    ): ViewEntity {
        try {
            $view = $this->views->ofId(new Id($id));
        } catch (ViewNotFoundException) {
            throw new NotFoundException();
        }

        $connection = $view->getConnection();

        if (
            !$this->policy->showsInterfaces()
            || !$view->getUser()->getId()->equals($user->getId())
            || !$connection->getWorkspace()->getId()->equals($ws->getId())
            || !$connection->isUsable()
            || !$this->policy->isAvailable($ws, $user)
            || !$this->policy->allows($ws, $connection->getConnector())
        ) {
            throw new NotFoundException();
        }

        return $view;
    }

    /**
     * Whether the member may change or remove a server their workspace
     * added. Catalogue connectors are the administrator's.
     */
    public function canManage(
        ConnectorEntity $connector,
        WorkspaceEntity $ws,
        UserEntity $user
    ): bool {
        $owner = $connector->getWorkspace();

        if ($connector->isCatalogue() || !$owner || !$owner->getId()->equals($ws->getId())) {
            return false;
        }

        return $connector->getCreatedBy()?->getId()->equals($user->getId())
            || $ws->getOwner()->getId()->equals($user->getId());
    }

    /**
     * @throws HttpException
     */
    public function denyUnlessCanManage(
        ConnectorEntity $connector,
        WorkspaceEntity $ws,
        UserEntity $user
    ): void {
        if (!$this->canManage($connector, $ws, $user)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }
}

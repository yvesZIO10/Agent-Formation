<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Resources\Api\ConnectionResource;
use Presentation\Resources\Api\ConnectorResource;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Builds what the connector endpoints return: the connector, the member's
 * own connection to it, and what the member may do with it.
 */
class ConnectorPresenter
{
    public function __construct(
        private ConnectorAccessControl $ac,
        private ConnectorPolicy $policy,
        private CredentialStore $credentials,
    ) {}

    /**
     * @param false|null|ConnectionEntity $connection The member's
     *  connection when already known -- null for none -- or false to look
     *  it up.
     */
    public function present(
        ConnectorEntity $connector,
        WorkspaceEntity $ws,
        UserEntity $user,
        bool $withTools = false,
        false|null|ConnectionEntity $connection = false,
    ): ConnectorResource {
        if ($connection === false) {
            $connection = $this->ac->connection($connector, $ws, $user);
        }

        $hasHeaders = !$connector->getHeaderSpecs()->isEmpty();

        return new ConnectorResource(
            $connector,
            $connection
                ? new ConnectionResource(
                    $connection,
                    $hasHeaders ? $this->headerNames($connection) : [],
                    $withTools
                )
                : null,
            $this->policy->allows($ws, $connector),
            $this->ac->canManage($connector, $ws, $user),
            $hasHeaders ? $this->credentials->sharedHeaderNames($connector) : [],
        );
    }

    /**
     * The headers the member has given a value -- names only, so the page
     * can say a value is saved without ever showing it.
     *
     * @return list<string>
     */
    private function headerNames(ConnectionEntity $connection): array
    {
        try {
            return array_keys($this->credentials->read($connection)->headers);
        } catch (SignInRequiredException) {
            return [];
        }
    }
}

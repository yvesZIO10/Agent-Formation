<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ToolEntity;
use Override;
use Presentation\Resources\DateTimeResource;

/**
 * A user's connection to a connector. Credentials are never included --
 * not even whether a token is held; the state says what the user needs to
 * know.
 */
class ConnectionResource implements JsonSerializable
{
    /**
     * @param list<string> $headers Headers the user has given a value.
     * @param bool $withTools Include the tools, in the server's order.
     */
    public function __construct(
        private ConnectionEntity $connection,
        private array $headers = [],
        private bool $withTools = false,
    ) {}

    #[Override]
    public function jsonSerialize(): array
    {
        $connection = $this->connection;
        $tools = iterator_to_array($connection->getTools(), false);

        $data = [
            'object' => 'connection',
            'id' => $connection->getId(),
            'state' => $connection->getState(),
            'state_message' => $connection->getStateMessage(),
            'status' => $connection->getStatus(),
            'headers' => $this->headers,
            'tool_count' => count($tools),
            'connected_at' => new DateTimeResource($connection->getConnectedAt()),
            'tools_synced_at' => new DateTimeResource($connection->getToolsSyncedAt()),
            'created_at' => new DateTimeResource($connection->getCreatedAt()),
        ];

        if ($this->withTools) {
            usort(
                $tools,
                static fn(ToolEntity $a, ToolEntity $b): int
                    => $a->getSortOrder()->value <=> $b->getSortOrder()->value
            );

            $data['tools'] = array_map(
                static fn(ToolEntity $tool) => new ConnectorToolResource($tool),
                $tools
            );
        }

        return $data;
    }
}

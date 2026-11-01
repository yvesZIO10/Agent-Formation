<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use AgentWork\Application\AgentDefinitions;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Avatawork: the Agents a workspace's connector can be opened to (k05) --
 * those available to the workspace that accept connectors.
 */
final class ConnectorAgents
{
    public function __construct(private ?AgentDefinitions $agents = null)
    {
    }

    /** @return list<array{id:string,name:string}> */
    public function options(WorkspaceEntity $workspace): array
    {
        $out = [];
        foreach ($this->agents?->availableFor($workspace) ?? [] as $agent) {
            if (AgentDefinitions::acceptsMcp($agent)) {
                $out[] = ['id' => (string) $agent['id'], 'name' => (string) $agent['name']];
            }
        }

        return $out;
    }

    /**
     * What a form sent, kept to Agents this workspace has: null opens the
     * connector to all of them.
     *
     * @return null|list<string>
     */
    public function keep(WorkspaceEntity $workspace, mixed $ids): ?array
    {
        if (!is_array($ids)) {
            return null;
        }

        $known = array_column($this->options($workspace), 'id');

        return array_values(array_intersect(array_map('strval', $ids), $known));
    }
}

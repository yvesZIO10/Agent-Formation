<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Mcp\Domain\Entities\ToolEntity;
use Override;

/**
 * One of a connection's tools, as the permissions page lists it.
 *
 * The name and description come from the server and are untrusted: the
 * page must render them as text, never as markup.
 */
class ConnectorToolResource implements JsonSerializable
{
    public function __construct(
        private ToolEntity $tool,
    ) {}

    #[Override]
    public function jsonSerialize(): array
    {
        $tool = $this->tool;
        $validity = $tool->getValidity();

        return [
            'object' => 'connector_tool',
            'key' => $tool->getToolKey(),
            'name' => $tool->getLabel(),
            'remote_name' => $tool->getRemoteName(),
            'description' => $tool->getDescription(),
            'group' => $tool->getGroup(),
            'permission' => $tool->getPermission(),
            'is_valid' => $validity->isValid,
            'is_app_only' => !$tool->getVisibility()->isModelVisible(),
            'invalid_reason' => $validity->reason,
        ];
    }
}

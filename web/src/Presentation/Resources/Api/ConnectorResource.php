<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Override;
use Presentation\Resources\DateTimeResource;

/**
 * A connector as a workspace member sees it, with their own connection to
 * it when they have one.
 *
 * Secrets are never included. The OAuth client is shown only to those who
 * may edit the connector, and even then its secret only as whether one is
 * set.
 */
class ConnectorResource implements JsonSerializable
{
    use Traits\TwigResource;

    /**
     * @param bool $isAvailable Whether the workspace's plan allows it.
     * @param bool $canManage Whether the member may edit or remove it.
     * @param list<string> $sharedHeaders Headers the administrator gave a
     *  shared value, so members need not.
     */
    public function __construct(
        private ConnectorEntity $connector,
        private ?ConnectionResource $connection = null,
        private bool $isAvailable = true,
        private bool $canManage = false,
        private array $sharedHeaders = [],
    ) {}

    #[Override]
    public function jsonSerialize(): array
    {
        $connector = $this->connector;
        $shared = array_map('strtolower', $this->sharedHeaders);

        $headers = array_map(
            static fn(array $spec): array => $spec + [
                'shared' => in_array(strtolower($spec['name']), $shared, true),
            ],
            $connector->getHeaderSpecs()->all()
        );

        $data = [
            'object' => 'connector',
            'id' => $connector->getId(),
            'name' => $connector->getName(),
            'description' => $connector->getDescription(),
            'tagline' => $connector->getTagline(),
            'category' => $connector->getCategory() ? [
                'id' => $connector->getCategory()->getId(),
                'title' => $connector->getCategory()->getTitle(),
            ] : null,
            'publisher' => $connector->getPublisher(),
            'links' => $connector->getLinks(),
            'tool_preview' => $connector->getToolPreview(),
            'is_verified' => $connector->isVerified(),
            'icon_url' => $connector->getIconUrl(),
            'server_url' => $connector->getServerUrl(),
            'is_custom' => $connector->getScope() === ConnectorScope::WORKSPACE,
            'auth_mode' => $connector->getAuthMode(),
            'header_specs' => $headers,
            'is_enabled' => $connector->isEnabled(),
            'is_available' => $this->isAvailable,
            'can_manage' => $this->canManage,
            // Avatawork (k05): null opens a workspace's connector to every Agent.
            'agent_ids' => $connector->getAgentIds(),
            'connection' => $this->connection,
            'created_at' => new DateTimeResource($connector->getCreatedAt()),
        ];

        if ($this->canManage) {
            $data['oauth_client_mode'] = $connector->getOAuthClientMode();
            $data['oauth_client_id'] = $connector->getOAuthClientId();
            $data['oauth_scopes'] = $connector->getOAuthScopes();
            $data['has_oauth_client_secret'] = $connector->getOAuthClientSecret();
        }

        return $data;
    }
}

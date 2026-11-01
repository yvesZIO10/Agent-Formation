<?php

declare(strict_types=1);

namespace Presentation\Resources\Admin\Api;

use JsonSerializable;
use Mcp\Domain\Entities\ConnectorEntity;
use Presentation\Resources\DateTimeResource;

/**
 * A connector as the admin panel sees it. Secrets are reported only as
 * whether they are set, unless their values are passed in for the edit form.
 */
class ConnectorResource implements JsonSerializable
{
    /**
     * @param array<string> $extend Relations to include in full: "workspace".
     * @param array{oauth_client_secret:?string,shared_headers:array<string,string>}|null $secrets
     *  The decrypted secrets, from ConnectorSecrets::reveal().
     */
    public function __construct(
        private ConnectorEntity $connector,
        private array $extend = [],
        private ?array $secrets = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function jsonSerialize(): array
    {
        $connector = $this->connector;

        $data = [
            'id' => $connector->getId(),
            'scope' => $connector->getScope(),
            'slug' => $connector->getSlug(),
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
            'verification' => $connector->getVerification(),
            'icon_url' => $connector->getIconUrl(),
            'server_url' => $connector->getServerUrl(),
            'auth_mode' => $connector->getAuthMode(),
            'oauth_client_mode' => $connector->getOAuthClientMode(),
            'oauth_client_id' => $connector->getOAuthClientId(),
            'oauth_scopes' => $connector->getOAuthScopes(),
            'has_oauth_client_secret' => $connector->getOAuthClientSecret(),
            'header_specs' => $connector->getHeaderSpecs(),
            'has_shared_credential' => $connector->getSharedCredential(),
            'max_tools' => $connector->getMaxTools(),
            'status' => $connector->getStatus(),
            'workspace' => $connector->getWorkspace()?->getId(),
            'created_at' => new DateTimeResource($connector->getCreatedAt()),
            'updated_at' => new DateTimeResource($connector->getUpdatedAt()),
        ];

        if ($this->secrets !== null) {
            $data['oauth_client_secret'] = $this->secrets['oauth_client_secret'];
            $data['shared_headers'] = (object) $this->secrets['shared_headers'];
        }

        $workspace = $connector->getWorkspace();

        if ($workspace && in_array('workspace', $this->extend, true)) {
            $data['workspace'] = new WorkspaceResource($workspace);
        }

        return $data;
    }
}

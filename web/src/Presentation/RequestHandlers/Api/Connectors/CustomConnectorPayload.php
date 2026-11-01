<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Mcp\Application\Commands\CreateConnectorCommand;
use Mcp\Application\Commands\UpdateConnectorCommand;

/**
 * What a member may set on a server their workspace adds: less than an
 * administrator -- no shared header values, no tool limit, no switch --
 * since the plan already decides whether custom connectors are allowed.
 */
trait CustomConnectorPayload
{
    /** @var array<string,string> */
    private const RULES = [
        'name' => 'string|max:64',
        'description' => 'nullable|string|max:1024',
        'server_url' => 'string|max:2048',
        'auth_mode' => 'string|in:none,oauth,oauth_on_demand',
        'oauth_client_id' => 'nullable|string|max:255',
        'oauth_client_secret' => 'nullable|string|max:1024',
        'header_specs' => 'array|max:4',
        'header_specs.*.name' => 'required|string|max:64',
        'header_specs.*.required' => 'boolean',
        // Avatawork (k05): values sent for the whole workspace, and the
        // Agents the connector is open to.
        'shared_headers' => 'nullable|array',
        'agent_ids' => 'nullable|array',
    ];

    /**
     * The workspace-wide header values typed in the form. Saved values are
     * never sent back, so an empty field means "keep".
     *
     * @param array<string,string> $saved
     * @return null|array<string,string> Null when the form sent none.
     */
    private function sharedHeaders(object $payload, array $saved = []): ?array
    {
        if (!property_exists($payload, 'shared_headers') || !is_object($payload->shared_headers) && !is_array($payload->shared_headers)) {
            return null;
        }

        $typed = array_filter(
            array_map('strval', (array) $payload->shared_headers),
            static fn (string $value): bool => trim($value) !== ''
        );

        return $typed + $saved;
    }

    private function apply(CreateConnectorCommand|UpdateConnectorCommand $cmd, object $payload): void
    {
        if ($cmd instanceof UpdateConnectorCommand) {
            if (property_exists($payload, 'name')) {
                $cmd->setName((string) $payload->name);
            }

            if (property_exists($payload, 'server_url')) {
                $cmd->setServerUrl((string) $payload->server_url);
            }
        }

        if (property_exists($payload, 'description')) {
            $cmd->setDescription($payload->description ?: null);
        }

        if (property_exists($payload, 'auth_mode')) {
            $cmd->setAuthMode((string) $payload->auth_mode);
        }

        if (property_exists($payload, 'header_specs')) {
            $cmd->setHeaderSpecs(json_decode(json_encode($payload->header_specs), true) ?: []);
        }

        if (property_exists($payload, 'oauth_client_id')) {
            // A missing secret keeps the stored one for the same client;
            // secrets are never sent back, so the form cannot echo it.
            $cmd->setOAuthClient(
                (string) $payload->oauth_client_id,
                property_exists($payload, 'oauth_client_secret') ? $payload->oauth_client_secret : null
            );
        }
    }
}

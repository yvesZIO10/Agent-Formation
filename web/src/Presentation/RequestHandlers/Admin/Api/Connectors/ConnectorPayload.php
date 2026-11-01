<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Mcp\Application\Commands\CreateConnectorCommand;
use Mcp\Application\Commands\UpdateConnectorCommand;
use Presentation\Exceptions\UnprocessableEntityException;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;
use Throwable;

/**
 * What the create and update endpoints share: reading the request body into
 * a command, and turning the connector domain's refusals into responses.
 */
trait ConnectorPayload
{
    /** @var array<string,string> */
    private const RULES = [
        'name' => 'string|max:64',
        'description' => 'nullable|string',
        'tagline' => 'nullable|string|max:160',
        'category_id' => 'nullable|string',
        'publisher_name' => 'nullable|string|max:128',
        'publisher_url' => 'nullable|string|max:512',
        'links' => 'nullable|array',
        'verification' => 'integer|in:0,1',
        'icon_url' => 'nullable|string|max:2048',
        'server_url' => 'string|max:2048',
        'auth_mode' => 'string|in:none,oauth,oauth_on_demand',
        'oauth_client_id' => 'nullable|string|max:255',
        'oauth_client_secret' => 'nullable|string',
        'oauth_scopes' => 'nullable|string|max:1024',
        'header_specs' => 'array|max:4',
        'header_specs.*.name' => 'required|string|max:64',
        'header_specs.*.required' => 'boolean',
        'shared_headers' => 'nullable|array',
        'max_tools' => 'nullable|integer|min:1',
        'status' => 'integer|in:0,1',
    ];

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

        if (property_exists($payload, 'auth_mode')) {
            $cmd->setAuthMode((string) $payload->auth_mode);
        }

        if (property_exists($payload, 'description')) {
            $cmd->setDescription($payload->description ?: null);
        }

        if (property_exists($payload, 'icon_url')) {
            $cmd->setIconUrl($payload->icon_url ?: null);
        }

        if (property_exists($payload, 'oauth_scopes')) {
            $cmd->setOAuthScopes($payload->oauth_scopes ?: null);
        }

        if (property_exists($payload, 'tagline')) {
            $cmd->setTagline($payload->tagline ?: null);
        }

        if (property_exists($payload, 'category_id')) {
            $cmd->setCategory($payload->category_id ?: null);
        }

        if (property_exists($payload, 'publisher_name') || property_exists($payload, 'publisher_url')) {
            $cmd->setPublisher(
                ($payload->publisher_name ?? null) ?: null,
                ($payload->publisher_url ?? null) ?: null,
            );
        }

        if (property_exists($payload, 'links')) {
            $cmd->setLinks(json_decode(json_encode($payload->links ?? []), true) ?: []);
        }

        if (property_exists($payload, 'verification')) {
            $cmd->setVerification((int) $payload->verification);
        }

        if (property_exists($payload, 'header_specs')) {
            $cmd->setHeaderSpecs(json_decode(json_encode($payload->header_specs), true) ?: []);
        }

        if (property_exists($payload, 'max_tools')) {
            $max = $payload->max_tools;
            $cmd->setMaxTools($max === null || $max === '' ? null : (int) $max);
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }

        if (property_exists($payload, 'oauth_client_id')) {
            // On update, a missing secret keeps the stored one for the same
            // client; an empty one removes it.
            $cmd->setOAuthClient(
                (string) $payload->oauth_client_id,
                property_exists($payload, 'oauth_client_secret') ? $payload->oauth_client_secret : null
            );
        }

        if (property_exists($payload, 'shared_headers') && $payload->shared_headers !== null) {
            $cmd->setSharedHeaders(json_decode(json_encode($payload->shared_headers), true) ?: []);
        }
    }

    /**
     * @throws UnprocessableEntityException
     */
    private function refuse(Throwable $th): never
    {
        if ($th instanceof CategoryNotFoundException) {
            throw new UnprocessableEntityException(
                'Category not found',
                param: 'category_id',
                previous: $th
            );
        }

        if ($th instanceof CryptoException) {
            // No encryption key: secrets cannot be stored, and are never
            // stored in the clear instead.
            // A fixed message: a crypto failure's own text never reaches a
            // client (ApiErrorSanitizationTest).
            throw new UnprocessableEntityException(
                'Connector secrets cannot be stored: the encryption key is missing or invalid.',
                previous: $th
            );
        }

        throw $th;
    }
}

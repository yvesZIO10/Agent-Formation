<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\StatusCode;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorDisabledException;
use Mcp\Infrastructure\OAuth\Exceptions\ClientIdRequiredException;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnprocessableEntityException;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;
use Throwable;

/**
 * Turns the ways connecting to a server can fail into responses. Every
 * message here was written for the user; none carries text the server
 * chose.
 */
trait ConnectionFailures
{
    /**
     * @throws HttpException
     */
    private function refuse(Throwable $th, ConnectorEntity $connector): never
    {
        if ($th instanceof ConnectorDisabledException) {
            throw new HttpException($th->getMessage(), StatusCode::FORBIDDEN, previous: $th);
        }

        if ($th instanceof ClientIdRequiredException && $connector->isCatalogue()) {
            throw new UnprocessableEntityException(
                'This server needs an OAuth client registered by hand. '
                    . 'Ask your administrator to set one up for this connector.',
                previous: $th
            );
        }

        if ($th instanceof SignInRequiredException && !$connector->usesOAuth()) {
            throw new UnprocessableEntityException(
                'The server refused the request. Check the request header values.',
                previous: $th
            );
        }

        if ($th instanceof OAuthException || $th instanceof CryptoException) {
            throw new UnprocessableEntityException($th->getMessage(), previous: $th);
        }

        if ($th instanceof SyncFailedException) {
            throw new HttpException($th->getMessage(), StatusCode::BAD_GATEWAY, previous: $th);
        }

        throw $th;
    }
}

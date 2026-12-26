<?php

declare(strict_types=1);

namespace Shared\Domain;

use Error;
use Psr\Http\Client\ClientExceptionInterface;
use Throwable;

/**
 * What the agent and its creator may read of a failure: our own words. What the language, a library or the network says
 * of it (a type, a query, an address of the platform) is for the log.
 */
final class OwnWords
{
    public static function are(Throwable $e): bool
    {
        return !$e instanceof Error && !$e instanceof ClientExceptionInterface && !str_contains(strtr($e->getFile(), '\\', '/'), '/vendor/');
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Psr\Http\Message\ServerRequestInterface;

/**
 * A connector interface's request body as plain arrays. What an interface
 * sends is passed on to its server as JSON, so objects must stay objects
 * all the way down rather than arrive half as stdClass.
 */
final class ViewPayload
{
    /**
     * @return array<string,mixed>
     */
    public static function of(ServerRequestInterface $request): array
    {
        $payload = json_decode((string) json_encode($request->getParsedBody()), true);

        return is_array($payload) ? $payload : [];
    }
}

<?php

declare(strict_types=1);

namespace Presentation\Validation;

use Psr\Http\Message\ServerRequestInterface;

final class WatchRequestBody
{
    /** @return array<string,mixed> */
    public function decode(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (!is_array($parsed) && !is_object($parsed)) {
            return [];
        }

        $decoded = json_decode((string) json_encode($parsed), true);

        return is_array($decoded) ? $decoded : [];
    }
}

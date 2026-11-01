<?php

declare(strict_types=1);

namespace Presentation\Services;

use DateTimeImmutable;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class PublicationExpiryParser
{
    public function parse(ServerRequestInterface $request): ?DateTimeImmutable
    {
        // A JSON body may be decoded as an object; casting keeps both accepted
        // request representations consistent.
        $body = (array) $request->getParsedBody();
        $value = $body['expires_at'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable((string) $value);
        } catch (Throwable $error) {
            throw new ValidationException(
                'Provide a valid expiry date.',
                'expires_at',
                previous: $error,
            );
        }
    }
}

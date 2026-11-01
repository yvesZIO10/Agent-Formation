<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;

trait PaginatesWatchLists
{
    /**
     * A JSON body decodes objects to stdClass, and `(array)` only casts the
     * top level: every nested object such as `config` silently became an empty
     * array. Decode the whole payload to associative arrays instead.
     *
     * @return array<string,mixed>
     */
    protected function jsonBody(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            $decoded = json_decode((string) json_encode($parsed), true);

            return is_array($decoded) ? $decoded : $parsed;
        }
        if (is_object($parsed)) {
            $decoded = json_decode((string) json_encode($parsed), true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /** @return array{offset:int,limit:int,page:int} */
    protected function pagination(ServerRequestInterface $request, int $defaultLimit = 20): array
    {
        $query = $request->getQueryParams();
        $page = $this->positiveInteger($query['page'] ?? null, 'page') ?? 1;
        // A larger page size stays backward compatible and is capped instead of
        // rejected; only values that cannot express a page size are refused.
        $limit = min(100, $this->positiveInteger($query['limit'] ?? null, 'limit') ?? $defaultLimit);

        return ['offset' => ($page - 1) * $limit, 'limit' => $limit, 'page' => $page];
    }

    /**
     * Query strings only ever carry scalars. Arrays, objects and non numeric
     * values are rejected instead of being coerced, so a malformed request
     * returns a 400 with the faulty parameter instead of a 500.
     */
    protected function scalarQueryParam(mixed $value, string $param): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) || is_object($value) || is_bool($value)) {
            throw new ValidationException($param . ' must be a single value.', $param);
        }

        return (string) $value;
    }

    private function positiveInteger(mixed $value, string $param): ?int
    {
        $raw = $this->scalarQueryParam($value, $param);
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $raw = trim($raw);
        if (!ctype_digit($raw) || (int) $raw < 1) {
            throw new ValidationException($param . ' must be a positive integer.', $param);
        }

        return (int) $raw;
    }
}

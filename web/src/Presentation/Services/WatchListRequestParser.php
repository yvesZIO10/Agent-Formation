<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\Validation\ValidationException;

final class WatchListRequestParser
{
    private const STATES = [
        'all',
        'active',
        'attention',
        'overdue',
        'paused',
        'degraded',
        'error',
        'archived',
    ];

    /** @param array<string,mixed> $params */
    public function parse(array $params): WatchListFilters
    {
        $query = mb_substr(trim((string) $this->scalar(
            $params['query'] ?? null,
            'query',
        )), 0, 160);
        $state = strtolower(trim((string) (
            $this->scalar($params['state'] ?? null, 'state') ?? 'all'
        )));
        $state = $state === '' ? 'all' : $state;

        if (!in_array($state, self::STATES, true)) {
            throw new ValidationException('Invalid watch state.', 'state');
        }

        return new WatchListFilters($query, $state);
    }

    private function scalar(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value) || is_object($value) || is_bool($value)) {
            throw new ValidationException(
                $field . ' must be a single value.',
                $field,
            );
        }

        return (string) $value;
    }
}

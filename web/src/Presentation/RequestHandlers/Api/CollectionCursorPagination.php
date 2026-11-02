<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use JsonException;
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\MaxResults;

final readonly class CollectionCursorPagination
{
    private function __construct(
        public int $limit,
        public int $offset,
    ) {
    }

    /** @param array<string,mixed> $params */
    public static function fromParams(array $params): self
    {
        $limit = min(50, max(1, (int) ($params['limit'] ?? 20)));
        $cursor = trim((string) ($params['cursor'] ?? ''));

        return new self($limit, $cursor === '' ? 0 : self::decode($cursor));
    }

    public function fetchLimit(): int
    {
        return min(MaxResults::MAX, $this->offset + $this->limit + 1);
    }

    /**
     * @template T
     * @param iterable<T> $items
     * @return array{items:list<T>,meta:array{has_more:bool,next_cursor:?string}}
     */
    public function page(iterable $items): array
    {
        $page = [];
        $position = 0;

        foreach ($items as $item) {
            if ($position++ < $this->offset) {
                continue;
            }

            $page[] = $item;
            if (count($page) > $this->limit) {
                break;
            }
        }

        $hasMore = count($page) > $this->limit;
        if ($hasMore) {
            array_pop($page);
        }

        return [
            'items' => $page,
            'meta' => [
                'has_more' => $hasMore,
                'next_cursor' => $hasMore
                    ? self::encode($this->offset + $this->limit)
                    : null,
            ],
        ];
    }

    private static function encode(int $offset): string
    {
        return rtrim(strtr(base64_encode(json_encode([
            'v' => 1,
            'offset' => $offset,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    private static function decode(string $cursor): int
    {
        $padding = strlen($cursor) % 4;
        if ($padding > 0) {
            $cursor .= str_repeat('=', 4 - $padding);
        }

        try {
            $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
            $payload = is_string($decoded)
                ? json_decode($decoded, true, flags: JSON_THROW_ON_ERROR)
                : null;
        } catch (JsonException) {
            $payload = null;
        }

        if (
            !is_array($payload)
            || ($payload['v'] ?? null) !== 1
            || !is_int($payload['offset'] ?? null)
            || $payload['offset'] < 0
        ) {
            throw new ValidationException('Invalid cursor.', 'cursor');
        }

        return $payload['offset'];
    }
}

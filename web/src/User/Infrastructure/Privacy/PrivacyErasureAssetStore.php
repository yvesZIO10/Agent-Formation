<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use JsonException;
use Ramsey\Uuid\UuidFactory;
use RuntimeException;

final class PrivacyErasureAssetStore
{
    private UuidFactory $uuids;

    public function __construct(private Connection $connection)
    {
        $this->uuids = new UuidFactory();
    }

    /** @return list<array<string,mixed>> */
    public function pending(string $requestId, string $kind): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, target_id, storage, object_key'
            . ' FROM privacy_erasure_asset WHERE request_id = ?'
            . " AND kind = ? AND status = 'pending' ORDER BY target_id",
            [$this->requestBytes($requestId), $kind],
            [ParameterType::BINARY, ParameterType::STRING]
        );
    }

    public function complete(mixed $assetId): void
    {
        $this->mark($assetId, 'completed');
    }

    public function retainAsShared(mixed $assetId): void
    {
        $this->mark($assetId, 'retained_shared');
    }

    public function pendingCount(string $requestId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM privacy_erasure_asset'
            . " WHERE request_id = ? AND status = 'pending'",
            [$this->requestBytes($requestId)],
            [ParameterType::BINARY]
        );
    }

    /** @return list<string> */
    public function completedFileTargetIds(string $requestId): array
    {
        return array_map(
            static fn(mixed $value): string => (string) $value,
            $this->connection->fetchFirstColumn(
                'SELECT target_id FROM privacy_erasure_asset'
                . " WHERE request_id = ? AND kind = 'file'"
                . " AND status = 'completed'",
                [$this->requestBytes($requestId)],
                [ParameterType::BINARY]
            )
        );
    }

    /** @param array<string,int> $increments */
    public function incrementCounters(
        string $requestId,
        array $increments,
    ): void {
        $this->connection->transactional(
            function (Connection $connection) use (
                $requestId,
                $increments,
            ): void {
                $requestBytes = $this->requestBytes($requestId);
                $encoded = $connection->fetchOne(
                    'SELECT counters FROM privacy_erasure_request WHERE id = ?',
                    [$requestBytes],
                    [ParameterType::BINARY]
                );
                $counters = $this->decodeCounters((string) $encoded);
                foreach ($increments as $key => $value) {
                    $counters[$key] = ($counters[$key] ?? 0) + max(0, $value);
                }
                $connection->update(
                    'privacy_erasure_request',
                    [
                        'counters' => json_encode(
                            $counters,
                            JSON_THROW_ON_ERROR
                        ),
                        'updated_at' => (new DateTimeImmutable())
                            ->format('Y-m-d H:i:s'),
                    ],
                    ['id' => $requestBytes],
                    ['id' => ParameterType::BINARY]
                );
            }
        );
    }

    private function mark(mixed $assetId, string $status): void
    {
        $this->connection->update(
            'privacy_erasure_asset',
            [
                'status' => $status,
                'completed_at' => (new DateTimeImmutable())
                    ->format('Y-m-d H:i:s'),
            ],
            ['id' => $this->binary($assetId)],
            ['id' => ParameterType::BINARY]
        );
    }

    /** @return array<string,int> */
    private function decodeCounters(string $value): array
    {
        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid erasure counter data.');
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid erasure counter data.');
        }

        $counters = [];
        foreach ($decoded as $key => $count) {
            if (is_string($key) && is_int($count) && $count >= 0) {
                $counters[$key] = $count;
            }
        }
        return $counters;
    }

    private function requestBytes(string $requestId): string
    {
        return $this->uuids->fromString($requestId)->getBytes();
    }

    private function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            return $contents === false ? '' : $contents;
        }

        return (string) $value;
    }
}

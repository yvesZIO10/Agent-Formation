<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use JsonException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use User\Application\Privacy\PrivacyErasurePreview;
use User\Application\Privacy\PrivacyErasureReceipt;
use User\Application\Privacy\PrivacyErasureStatus;
use User\Application\Privacy\PrivacyErasureStep;
use User\Application\Privacy\PrivacyGovernanceDecision;
use User\Domain\Entities\UserEntity;

final class PrivacyErasureStore
{
    private const TABLES = [
        'privacy_erasure_request',
        'privacy_erasure_outbox',
        'privacy_erasure_asset',
        'privacy_legal_hold',
    ];

    private PrivacyErasureStepCoordinator $steps;

    public function __construct(private Connection $connection)
    {
        $this->steps = new PrivacyErasureStepCoordinator($this->connection);
    }

    public function steps(): PrivacyErasureStepCoordinator
    {
        return $this->steps;
    }

    public function assertReady(): void
    {
        if (!$this->isReady()) {
            throw new RuntimeException(
                'Privacy erasure storage is not migrated.'
            );
        }
    }

    public function isReady(): bool
    {
        return $this->connection->createSchemaManager()->tablesExist(
            self::TABLES
        );
    }

    public function createOrLoad(
        UserEntity $user,
        string $subjectDigest,
        PrivacyErasurePreview $preview,
        PrivacyAssetPlan $assets,
        PrivacyGovernanceDecision $decision,
    ): PrivacyErasureReceipt {
        $this->assertReady();
        $existing = $this->rowByDigest($subjectDigest);
        if ($existing !== null) {
            return $this->receipt($existing);
        }

        $requestId = Uuid::uuid4();
        $now = new DateTimeImmutable();
        $status = $decision->allowed
            ? PrivacyErasureStatus::QUEUED
            : ($decision->legalHold
                ? PrivacyErasureStatus::HELD
                : PrivacyErasureStatus::BLOCKED);

        try {
            $this->connection->transactional(function (Connection $connection) use (
                $user,
                $subjectDigest,
                $preview,
                $assets,
                $decision,
                $requestId,
                $now,
                $status,
            ): void {
                $connection->insert('privacy_erasure_request', [
                    'id' => $requestId->getBytes(),
                    'user_id' => $user->getId()->getValue()->getBytes(),
                    'subject_digest' => $subjectDigest,
                    'status' => $status->value,
                    'policy_version' => $decision->policyVersion,
                    'preview' => json_encode(
                        $preview,
                        JSON_THROW_ON_ERROR
                    ),
                    'counters' => '{}',
                    'failure_code' => null,
                    'created_at' => $now->format('Y-m-d H:i:s'),
                    'updated_at' => $now->format('Y-m-d H:i:s'),
                    'completed_at' => null,
                    'lock_version' => 1,
                ], [
                    'id' => ParameterType::BINARY,
                    'user_id' => ParameterType::BINARY,
                ]);

                foreach (PrivacyErasureStep::ordered() as $sequence => $step) {
                    $connection->insert('privacy_erasure_outbox', [
                        'id' => Uuid::uuid4()->getBytes(),
                        'request_id' => $requestId->getBytes(),
                        'step' => $step->value,
                        'sequence_no' => $sequence,
                        'status' => 'pending',
                        'attempts' => 0,
                        'available_at' => $now->format('Y-m-d H:i:s'),
                    ], [
                        'id' => ParameterType::BINARY,
                        'request_id' => ParameterType::BINARY,
                    ]);
                }

                foreach ($assets->files as $file) {
                    $this->insertAsset(
                        $connection,
                        $requestId->getBytes(),
                        'file',
                        $file['id'],
                        $file['storage'],
                        $file['object_key']
                    );
                }
                foreach ($assets->embeddings as $embeddingId) {
                    $this->insertAsset(
                        $connection,
                        $requestId->getBytes(),
                        'embedding',
                        $embeddingId,
                        null,
                        null
                    );
                }
            });
        } catch (UniqueConstraintViolationException) {
            $existing = $this->rowByDigest($subjectDigest);
            if ($existing === null) {
                throw new RuntimeException(
                    'Privacy erasure request could not be recovered.'
                );
            }

            return $this->receipt($existing);
        }

        return $this->receiptById($requestId->toString());
    }

    public function receiptByDigest(string $subjectDigest): ?PrivacyErasureReceipt
    {
        $this->assertReady();
        $row = $this->rowByDigest($subjectDigest);
        return $row === null ? null : $this->receipt($row);
    }

    public function receiptById(string $requestId): PrivacyErasureReceipt
    {
        $row = $this->requestRow($requestId);
        return $this->receipt($row);
    }

    public function subjectDigest(string $requestId): string
    {
        return (string) $this->requestRow($requestId)['subject_digest'];
    }

    public function userId(string $requestId): string
    {
        $value = $this->requestRow($requestId)['user_id'] ?? null;
        $binary = $this->binary($value);
        if (strlen($binary) !== 16) {
            throw new RuntimeException('Erasure subject is no longer available.');
        }

        return $binary;
    }

    public function finalize(string $requestId): void
    {
        $requestBytes = Uuid::fromString($requestId)->getBytes();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->connection->transactional(
            function (Connection $connection) use (
                $requestBytes,
                $now,
            ): void {
                $connection->update(
                    'privacy_erasure_request',
                    [
                        'user_id' => null,
                        'status' => PrivacyErasureStatus::COMPLETED->value,
                        'failure_code' => null,
                        'updated_at' => $now,
                        'completed_at' => $now,
                    ],
                    ['id' => $requestBytes],
                    ['id' => ParameterType::BINARY]
                );
                $connection->delete(
                    'privacy_erasure_asset',
                    ['request_id' => $requestBytes],
                    ['request_id' => ParameterType::BINARY]
                );
            }
        );
    }

    private function insertAsset(
        Connection $connection,
        string $requestId,
        string $kind,
        string $targetId,
        ?string $storage,
        ?string $objectKey,
    ): void {
        $connection->insert('privacy_erasure_asset', [
            'id' => Uuid::uuid4()->getBytes(),
            'request_id' => $requestId,
            'kind' => $kind,
            'target_id' => $targetId,
            'storage' => $storage,
            'object_key' => $objectKey,
            'status' => 'pending',
            'completed_at' => null,
        ], [
            'id' => ParameterType::BINARY,
            'request_id' => ParameterType::BINARY,
        ]);
    }

    /** @return array<string,mixed>|null */
    private function rowByDigest(string $digest): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM privacy_erasure_request WHERE subject_digest = ?',
            [$digest]
        );

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed> */
    private function requestRow(string $requestId): array
    {
        $this->assertReady();
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM privacy_erasure_request WHERE id = ?',
            [Uuid::fromString($requestId)->getBytes()],
            [ParameterType::BINARY]
        );
        if ($row === false) {
            throw new RuntimeException('Privacy erasure receipt was not found.');
        }

        return $row;
    }

    /** @param array<string,mixed> $row */
    private function receipt(array $row): PrivacyErasureReceipt
    {
        $status = PrivacyErasureStatus::tryFrom((string) $row['status']);
        if ($status === null) {
            throw new RuntimeException('Invalid privacy erasure status.');
        }

        return new PrivacyErasureReceipt(
            Uuid::fromBytes($this->binary($row['id']))->toString(),
            substr((string) $row['subject_digest'], 0, 16),
            $status,
            $this->decodeCounters((string) $row['counters']),
            isset($row['failure_code'])
                ? (string) $row['failure_code']
                : null,
            isset($row['completed_at'])
                ? (string) $row['completed_at']
                : null,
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

    private function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            return $contents === false ? '' : $contents;
        }

        return (string) $value;
    }
}

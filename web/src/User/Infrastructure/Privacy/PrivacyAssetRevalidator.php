<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use Ramsey\Uuid\UuidFactory;
use RuntimeException;

final class PrivacyAssetRevalidator
{
    private UuidFactory $uuids;

    public function __construct(
        private PrivacyInventoryService $inventory,
    ) {
        $this->uuids = new UuidFactory();
    }

    public function fileRemainsExclusive(
        string $targetId,
        string $userId,
    ): bool {
        return $this->inventory->fileIsExclusiveToErasure(
            $this->assetId($targetId),
            $this->userId($userId),
        );
    }

    private function assetId(string $value): string
    {
        try {
            return $this->uuids->fromString($value)->getBytes();
        } catch (\Throwable $error) {
            throw new RuntimeException(
                'Invalid erasure asset identifier.',
                previous: $error,
            );
        }
    }

    private function userId(string $value): string
    {
        if (strlen($value) !== 16) {
            throw new RuntimeException('Invalid erasure subject identifier.');
        }
        return $value;
    }
}

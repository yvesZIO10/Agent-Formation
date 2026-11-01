<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use Ai\Domain\Embedding\VectorStoreInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\FileSystemInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

final class PrivacyStorageEraser
{
    public function __construct(
        private PrivacyErasureStore $store,
        private PrivacyErasureAssetStore $assets,
        private PrivacyAssetRevalidator $revalidator,
        private VectorStoreInterface $vectors,
        private CdnInterface $cdn,
        private PrivateStorageInterface $privateStorage,
    ) {
    }

    public function deleteEmbeddings(string $requestId): int
    {
        $deleted = 0;
        $retained = 0;
        $userId = $this->store->userId($requestId);
        foreach ($this->assets->pending($requestId, 'embedding') as $asset) {
            $target = (string) $asset['target_id'];
            if (!$this->revalidator->embeddingRemainsExclusive($target, $userId)) {
                $this->assets->retainAsShared($asset['id']);
                $retained++;
                continue;
            }

            $this->vectors->remove(new Id($target));
            $this->assets->complete($asset['id']);
            $deleted++;
        }

        if ($deleted > 0) {
            $this->assets->incrementCounters(
                $requestId,
                ['embeddings_deleted' => $deleted]
            );
        }
        if ($retained > 0) {
            $this->assets->incrementCounters(
                $requestId,
                ['embeddings_reclassified_as_shared' => $retained]
            );
        }
        return $deleted;
    }

    public function deleteFiles(string $requestId): int
    {
        $deleted = 0;
        $retained = 0;
        $userId = $this->store->userId($requestId);
        foreach ($this->assets->pending($requestId, 'file') as $asset) {
            $target = (string) $asset['target_id'];
            if (!$this->revalidator->fileRemainsExclusive($target, $userId)) {
                $this->assets->retainAsShared($asset['id']);
                $retained++;
                continue;
            }

            $storage = $this->storageFor((string) $asset['storage']);
            $objectKey = trim((string) $asset['object_key']);
            if ($objectKey === '' || str_contains($objectKey, "\0")) {
                throw new RuntimeException('Invalid file erasure target.');
            }

            if ($storage->fileExists($objectKey)) {
                $storage->delete($objectKey);
            }
            $this->assets->complete($asset['id']);
            $deleted++;
        }

        if ($deleted > 0) {
            $this->assets->incrementCounters(
                $requestId,
                ['files_deleted' => $deleted]
            );
        }
        if ($retained > 0) {
            $this->assets->incrementCounters(
                $requestId,
                ['files_reclassified_as_shared' => $retained]
            );
        }
        return $deleted;
    }

    private function storageFor(string $storage): FileSystemInterface
    {
        if ($storage === PrivateStorageInterface::LOOKUP_KEY) {
            return $this->privateStorage;
        }
        if ($storage === $this->cdn->getAdapterLookupKey()) {
            return $this->cdn;
        }

        throw new RuntimeException('Unknown file storage adapter.');
    }
}

<?php

declare(strict_types=1);

namespace File\Infrastructure;

use File\Domain\Entities\AbstractFileEntity;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\FileSystemInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

class FileService
{
    public function __construct(
        private CdnInterface $cdn,
        private PrivateStorageInterface $privateStorage,
    ) {
    }

    public function getFileContents(AbstractFileEntity $file): string
    {
        return $this->storageFor($file)->read($file->getObjectKey()->value);
    }
    /** @return resource */
    public function getFileStream(AbstractFileEntity $file)
    {
        return $this->storageFor($file)->readStream($file->getObjectKey()->value);
    }

    public function delete(AbstractFileEntity $file): void
    {
        $storage = $this->storageFor($file);
        $path = $file->getObjectKey()->value;

        if ($storage->fileExists($path)) {
            $storage->delete($path);
        }
    }

    /** Resume a server-recorded deletion after its database reference was removed. */
    public function deleteRecordedObject(string $storageName, string $path): void
    {
        $storage = $storageName === PrivateStorageInterface::LOOKUP_KEY ? $this->privateStorage : $this->cdn;
        if ($storage->fileExists($path)) {
            $storage->delete($path);
        }
    }

    private function storageFor(AbstractFileEntity $file): FileSystemInterface
    {
        if ($file->getStorage()->value === PrivateStorageInterface::LOOKUP_KEY) {
            return $this->privateStorage;
        }

        return $this->cdn;
    }
}

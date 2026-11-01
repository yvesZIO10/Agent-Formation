<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Application;
use File\Domain\Entities\FileEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

class FileResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private FileEntity $file,
        private ?string $contextUrl = null,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $file = $this->file;


        $url = $this->contextUrl;
        if (
            $url === null
            && $file->getStorage()->value !== PrivateStorageInterface::LOOKUP_KEY
        ) {
            $url = $file->getUrl()->value;
            $cdn = Application::make(CdnInterface::class);

            if ($file->getStorage()->value === $cdn->getAdapterLookupKey()) {
                $url = $cdn->getUrl($file->getObjectKey()->value);
            }
        }

        return [
            'object' => 'file',
            'id' => $file->getId(),
            'created_at' => new DateTimeResource($file->getCreatedAt()),
            'updated_at' => new DateTimeResource($file->getUpdatedAt()),

            'url' => $url,
            'size' => $file->getSize(),

            'extension' => $file->getExtension(),
            // Le nom d'origine d'une pièce jointe, quand il a été gardé.
            'name' => is_string($file->getMeta('name')) ? $file->getMeta('name') : null,
            'is_vectorized' => $file->isVectorized(),
            'meta' => $file->getMeta(),
        ];
    }
}

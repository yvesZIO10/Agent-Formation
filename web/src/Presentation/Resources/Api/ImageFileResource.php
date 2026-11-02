<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Application;
use File\Domain\Entities\ImageFileEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

class ImageFileResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ImageFileEntity $file,
        private ?string $contextUrl = null,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $file = $this->file;

        $url = $this->contextUrl;
        if ($url === null) {
            if ($file->getStorage()->value === PrivateStorageInterface::LOOKUP_KEY) {
                $url = null;
            } else {
                $url = $file->getUrl()->value;
                $cdn = Application::make(CdnInterface::class);
                if ($file->getStorage()->value === $cdn->getAdapterLookupKey()) {
                    $url = $cdn->getUrl($file->getObjectKey()->value);
                }
            }
        }

        return [
            'object' => 'image_file',
            'id' => $file->getId(),
            'created_at' => new DateTimeResource($file->getCreatedAt()),
            'updated_at' => new DateTimeResource($file->getUpdatedAt()),

            'url' => $url,
            'size' => $file->getSize(),

            'width' => $file->getWidth(),
            'height' => $file->getHeight(),
            'blur_hash' => $file->getBlurHash(),

            'extension' => $file->getExtension(),
            'meta' => $file->getMeta(),
        ];
    }
}

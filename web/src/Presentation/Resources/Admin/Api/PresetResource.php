<?php

declare(strict_types=1);

namespace Presentation\Resources\Admin\Api;

use Presentation\Resources\Admin\Api\CategoryResource;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use JsonSerializable;
use Preset\Domain\Entities\PresetEntity;
use Presentation\Resources\Api\FileResource as PublicFileResource;
use Presentation\Resources\Api\ImageFileResource;
use Presentation\Resources\DateTimeResource;

class PresetResource implements JsonSerializable
{
    /**
     * @param PresetEntity $preset
     * @return void
     */
    public function __construct(
        private PresetEntity $preset
    ) {
    }

    /** @return array  */
    public function jsonSerialize(): array
    {
        $preset = $this->preset;

        $output = [
            'id' => $preset->getId(),
            'type' => $preset->getType(),
            'status' => $preset->getStatus(),
            'title' => $preset->getTitle(),
            'description' => $preset->getDescription(),
            'image' => $preset->getImage(),
            'color' => $preset->getColor(),
            'model' => $preset->getModel(),
            'is_locked' => $preset->isLocked(),
            'created_at' => new DateTimeResource($preset->getCreatedAt()),
            'updated_at' => new DateTimeResource($preset->getUpdatedAt()),
            'category' => $preset->getCategory()
                ? new CategoryResource($preset->getCategory())
                : null,

            // Admins always see the prompt. Locking governs what the *end
            // user* is shown, not what the author who set it can read back.
            'template' => $preset->getTemplate(),
            'settings' => $preset->getSettings(),
            'preview' => $preset->getPreviewFile()
                ? new ImageFileResource($preset->getPreviewFile())
                : null,
            'hover_preview' => $this->hoverPreview(),
        ];

        return $output;
    }

    private function hoverPreview(): ?JsonSerializable
    {
        $file = $this->preset->getHoverFile();

        return match (true) {
            $file instanceof ImageFileEntity => new ImageFileResource($file),
            $file instanceof FileEntity => new PublicFileResource($file),
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\ImageEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ImageResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(private ImageEntity $image)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $i = $this->image;
        $preset = new GenerationPresetResource($i);
        $hidden = $preset->isRecipeHidden();

        return [
            'object' => 'image',
            'id' => $i->getId(),
            'model' => $hidden ? null : $i->getModel(),
            'visibility' => $i->getVisibility(),
            'is_temporary' => $i->isTemporary(),
            'expires_at' => new DateTimeResource($i->getExpiresAt()),
            'is_community' => $i->isSharedToCommunity(),
            'title' => $i->getTitle(),
            'cost' => $i->getCost(),
            'created_at' => new DateTimeResource($i->getCreatedAt()),
            'updated_at' => new DateTimeResource($i->getUpdatedAt()),
            'state' => $i->getState(),
            'progress' => $i->getProgress(),
            'params' => new GenerationParamsResource(
                $i->getRequestParams(),
                $preset->withheldKeys()
            ),
            'preset' => $preset,
            'input_files' => new InputFilesResource($i),
            'output_file' => $i->getOutputFile() ? new ImageFileResource($i->getOutputFile()) : null,
            'output_files' => array_map(static fn ($file) => new ImageFileResource($file), $i->getOutputFiles()),
            'user' => new UserResource($i->getUser()),
            'meta' => LibraryItemMetaResourceFilter::publicMeta($i->getMeta()),
            ...$this->resourceAccessEnvelope($i),
        ];
    }
}

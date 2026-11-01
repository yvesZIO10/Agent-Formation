<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Preset\Domain\Entities\PresetEntity;

/** Un style du Studio tel que le panneau de création le consomme. */
class StyleResource implements JsonSerializable
{
    public function __construct(
        private PresetEntity $preset,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $preset = $this->preset;
        $image = trim((string) $preset->getImage()->value);

        return [
            'object' => 'style',
            'id' => $preset->getId(),
            'scope' => $preset->getScope(),
            'title' => $preset->getTitle(),
            'description' => $preset->getDescription(),
            'template' => $preset->getTemplate(),
            // Le champ `image` des presets porte une icône Tabler pour
            // PromptKit ; pour un style c'est l'adresse de la vignette.
            'image' => str_starts_with($image, 'http') || str_starts_with($image, '/') ? $image : null,
            'color' => $preset->getColor(),
            'user' => $preset->getUser()
                ? ['id' => $preset->getUser()->getId()]
                : null,
            'workspace' => $preset->getWorkspace()
                ? ['id' => $preset->getWorkspace()->getId()]
                : null,
            'created_at' => new DateTimeResource($preset->getCreatedAt()),
        ];
    }
}

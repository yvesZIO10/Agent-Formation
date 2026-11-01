<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use JsonSerializable;
use Override;
use Preset\Domain\Entities\PresetEntity;

/**
 * The template a generation came from, and what that template's lock means for
 * everyone else who can now see the generation.
 *
 * A locked template withholds its prompt, its model and the params its author
 * pinned. That has to hold for the generation too, and for *everyone* --
 * including the person who ran it, who never saw the prompt in the composer
 * and should not find it in their own Details panel either.
 *
 * PresetRequestComposer::recorded() is the real guard: the composed prompt is
 * never written to request_params in the first place. This is the second one,
 * covering rows written by any path that forgets.
 *
 * What a generation from a locked template shows is what it made and which
 * template made it -- not how.
 */
final class GenerationPresetResource implements JsonSerializable
{
    public function __construct(
        private AbstractLibraryItemEntity $item
    ) {}

    /** Whether the recipe behind this generation is kept back. */
    public function isRecipeHidden(): bool
    {
        $preset = $this->item->getPreset();

        return $preset instanceof PresetEntity && $preset->isLocked();
    }

    /**
     * Param keys to drop from the payload.
     *
     * @return string[]
     */
    public function withheldKeys(): array
    {
        if (!$this->isRecipeHidden()) {
            return [];
        }

        $preset = $this->item->getPreset();

        return array_merge(
            ['prompt', 'negative_prompt'],
            array_keys($preset->getSettings()->getParams())
        );
    }

    /**
     * The credit shown in place of the prompt: which template made this, so a
     * reader can go and use it themselves.
     */
    #[Override]
    public function jsonSerialize(): ?array
    {
        $preset = $this->item->getPreset();

        if (!$preset instanceof PresetEntity || !$preset->getType()->isTemplate()) {
            return null;
        }

        return [
            'id' => $preset->getId(),
            'title' => $preset->getTitle(),
            'is_locked' => $preset->isLocked(),
            'preview' => $preset->getPreviewFile()
                ? new ImageFileResource($preset->getPreviewFile())
                : null,
        ];
    }
}

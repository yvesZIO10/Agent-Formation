<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use JsonSerializable;
use Override;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Resources\DateTimeResource;
use Preset\Domain\Entities\PresetEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A preset as the end user may see it.
 *
 * The prompt is the product here, so what this omits matters as much as what
 * it emits:
 *
 * - Writer presets never expose `template`. The wizard collects answers and
 *   the server fills the prompt; the browser never holds it.
 * - A **locked** image/video template exposes neither `template` nor the
 *   values its author pinned. Hiding those in the UI while shipping them in
 *   the payload would make "locked" a decoration -- devtools would undo it.
 * - Its `model` **is** exposed, because the composer is built out of the
 *   model: how many images may be attached, which params the options modal
 *   offers, how long a prompt may be. Withheld, the composer goes on
 *   describing whichever model ran last, and offers settings the generation
 *   will not use. The model is the weakest part of the recipe -- the plan has
 *   to grant it for a locked template to run at all, so the user could reach
 *   it directly anyway. The prompt and the pinned values are what the lock
 *   is actually for, and those still never leave the server.
 * - An **unlocked** template exposes all three, because the user is meant to
 *   read and edit them.
 */
class PresetResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    /**
     * @param null|WorkspaceEntity $workspace when given, the payload carries a
     *        `granted` flag so the client can draw the upgrade padlock. It
     *        cannot work this out for itself: a locked template withholds the
     *        very model whose grant decides the answer.
     */
    public function __construct(
        private PresetEntity $preset,
        private ?WorkspaceEntity $workspace = null
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $preset = $this->preset;
        $isTemplate = $preset->getType()->isTemplate();
        $isLocked = $isTemplate && $preset->isLocked();

        $output = [
            'object' => 'preset',
            'id' => $preset->getId(),
            'type' => $preset->getType(),
            'title' => $preset->getTitle(),
            'description' => $preset->getDescription(),
            'image' => $preset->getImage(),
            'color' => $preset->getColor(),
            'created_at' => new DateTimeResource($preset->getCreatedAt()),
            'updated_at' => new DateTimeResource($preset->getUpdatedAt()),
            'category' => $preset->getCategory()
                ? new CategoryResource($preset->getCategory())
                : null,
        ];

        $output += $this->resourceAccessEnvelope($preset);

        if ($this->workspace) {
            $output['granted'] = PresetAccessControl::grants(
                $preset,
                $this->workspace
            );
        }

        // Locked or not: the client cannot lay out a composer without knowing
        // what will run in it. See the note above.
        $output['model'] = $preset->getModel();

        if ($isTemplate) {
            $output['is_locked'] = $preset->isLocked();
            $output['preview'] = $preset->getPreviewFile()
                ? new ImageFileResource($preset->getPreviewFile())
                : null;
            $output['hover_preview'] = $this->hoverPreview();

            // The client needs the input requirement whether or not the
            // preset is locked -- it gates the submit button either way.
            $settings = $preset->getSettings();
            $output['inputs'] = $settings->getInputs();
            $output['allow_extra_prompt'] = $settings->allowsExtraPrompt();

            if ($isLocked) {
                // Keys, not values. The client needs to know which chips to
                // withdraw from the composer; what the admin set them *to* is
                // part of the recipe and stays on the server.
                $output['pinned_params'] = array_keys($settings->getParams());
            } else {
                $output['template'] = $preset->getTemplate();

                // An object even when empty -- see Settings::jsonSerialize().
                $output['params'] = (object) $settings->getParams();
            }
        }

        return $output;
    }

    private function hoverPreview(): ?JsonSerializable
    {
        $file = $this->preset->getHoverFile();

        return match (true) {
            $file instanceof ImageFileEntity => new ImageFileResource($file),
            $file instanceof FileEntity => new FileResource($file),
            default => null,
        };
    }
}

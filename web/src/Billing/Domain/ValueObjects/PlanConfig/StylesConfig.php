<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

/** Les styles du Studio (image et vidéo) : bibliothèque, styles personnels, partage. */
class StylesConfig implements JsonSerializable
{
    public function __construct(
        public readonly bool $isEnabled = true,
        public readonly ?int $customStylesLimit = null,
        public readonly bool $workspaceStylesEnabled = true,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'is_enabled' => $this->isEnabled,
            'custom_styles_limit' => $this->customStylesLimit,
            'workspace_styles_enabled' => $this->workspaceStylesEnabled,
        ];
    }
}

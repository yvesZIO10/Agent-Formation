<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

class WriterConfig implements JsonSerializable
{
    public function __construct(
        public readonly bool $isEnabled,
        public readonly ?int $customTemplatesLimit = null,
        public readonly bool $workspaceTemplatesEnabled = false,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'is_enabled' => $this->isEnabled,
            'custom_templates_limit' => $this->customTemplatesLimit,
            'workspace_templates_enabled' => $this->workspaceTemplatesEnabled,
        ];
    }
}

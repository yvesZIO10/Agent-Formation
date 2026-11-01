<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Container\Attributes\Inject;
use Presentation\Exceptions\NotFoundException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Memory requires an explicit platform switch and an explicit plan grant.
 */
final class MemoryFeatureGate
{
    private bool $platformEnabled;

    public function __construct(
        #[Inject('option.features.tools.memory.is_enabled')]
        mixed $platformEnabled = null,
    ) {
        $this->platformEnabled = (bool) $platformEnabled;
    }

    public function isEnabledFor(?WorkspaceEntity $workspace): bool
    {
        $config = $workspace
            ?->getSubscription()
            ?->getPlan()
            ?->getConfig();

        return $this->platformEnabled
            && $config !== null
            && $config->memory->isEnabled
            && ($config->tools['memory'] ?? false);
    }

    public function assertEnabled(WorkspaceEntity $workspace): void
    {
        if (!$this->isEnabledFor($workspace)) {
            throw new NotFoundException();
        }
    }
}

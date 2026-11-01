<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Container\Attributes\Inject;
use Presentation\Exceptions\NotFoundException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Brainstorm has its own rollout switch and plan entitlement.
 *
 * Chat remains a prerequisite, but enabling Chat alone must never expose a
 * feature that is still limited to the QA canary.
 */
final class BrainstormFeatureGate
{
    private bool $platformEnabled;

    public function __construct(
        private ChatFeatureGate $chat,
        #[Inject('option.features.brainstorm.is_enabled')]
        mixed $platformEnabled = null,
    ) {
        $this->platformEnabled = (bool) $platformEnabled;
    }

    public function isEnabledFor(?WorkspaceEntity $workspace): bool
    {
        if (
            !$this->platformEnabled
            || !$workspace instanceof WorkspaceEntity
            || !$this->chat->isEnabledFor($workspace)
        ) {
            return false;
        }

        return (bool) ($workspace
            ->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->tools['brainstorm'] ?? false);
    }

    public function assertEnabled(WorkspaceEntity $workspace): void
    {
        if (!$this->isEnabledFor($workspace)) {
            throw new NotFoundException();
        }
    }
}

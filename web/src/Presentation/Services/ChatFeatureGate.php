<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Container\Attributes\Inject;
use Presentation\Exceptions\NotFoundException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One source of truth for the platform and plan Chat switches.
 *
 * The platform option and workspace entitlement are evaluated together so
 * every Chat surface enforces the same availability rule.
 */
final class ChatFeatureGate
{
    private bool $platformEnabled;

    public function __construct(
        #[Inject('option.features.chat.is_enabled')]
        mixed $platformEnabled = null,
    ) {
        $this->platformEnabled = (bool) $platformEnabled;
    }

    public function isEnabledFor(?WorkspaceEntity $workspace = null): bool
    {
        if (!$this->platformEnabled) {
            return false;
        }

        if (!$workspace instanceof WorkspaceEntity) {
            return true;
        }

        return $workspace
            ->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->chat
            ?->isEnabled ?? false;
    }

    public function assertEnabled(WorkspaceEntity $workspace): void
    {
        if (!$this->isEnabledFor($workspace)) {
            throw new NotFoundException();
        }
    }
}

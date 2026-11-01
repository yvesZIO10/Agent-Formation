<?php

declare(strict_types=1);

namespace Tests\Support;

use Watch\Application\Services\WatchQuotaTransactionInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ImmediateWatchQuotaTransaction implements WatchQuotaTransactionInterface
{
    public function forWorkspace(WorkspaceEntity $workspace, callable $operation): mixed
    {
        return $operation();
    }

    public function forWatch(
        WatchEntity $watch,
        callable $operation,
        ?WatchRunEntity $run = null,
    ): mixed {
        return $operation();
    }
}

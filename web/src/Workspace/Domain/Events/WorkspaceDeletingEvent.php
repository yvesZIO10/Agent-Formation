<?php

declare(strict_types=1);

namespace Workspace\Domain\Events;

use Easy\EventDispatcher\Attributes\Listener;
use Workspace\Infrastructure\Listeners\PurgeWorkspaceStorage;

#[Listener(PurgeWorkspaceStorage::class)]
class WorkspaceDeletingEvent extends AbstractWorkspaceEvent
{
}

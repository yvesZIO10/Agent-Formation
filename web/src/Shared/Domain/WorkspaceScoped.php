<?php

declare(strict_types=1);

namespace Shared\Domain;

/**
 * Marks an entity that belongs to one workspace, through a workspace_id
 * column: {@see \Shared\Infrastructure\Tenancy\WorkspaceFilter} hides it
 * outside the current workspace.
 */
interface WorkspaceScoped
{
}

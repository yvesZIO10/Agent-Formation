<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

enum WorkspaceKind: string
{
    case PERSONAL = 'personal';
    case SHARED = 'shared';
}

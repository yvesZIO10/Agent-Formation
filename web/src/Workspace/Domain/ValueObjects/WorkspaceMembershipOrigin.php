<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

enum WorkspaceMembershipOrigin: string
{
    case LOCAL = 'local';
    case MICROSOFT = 'microsoft';
    case SCIM = 'scim';
}

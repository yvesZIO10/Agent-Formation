<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

enum WorkspaceMembershipStatus: string
{
    case ACTIVE = 'active';
    case SUSPENDED = 'suspended';
    case REVOKED = 'revoked';
}

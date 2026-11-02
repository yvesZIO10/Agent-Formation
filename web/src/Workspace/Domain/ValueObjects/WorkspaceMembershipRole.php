<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

enum WorkspaceMembershipRole: string
{
    case VIEWER = 'viewer';
    case EDITOR = 'editor';
    case MANAGER = 'manager';

    public function canManage(): bool
    {
        return $this === self::MANAGER;
    }
}

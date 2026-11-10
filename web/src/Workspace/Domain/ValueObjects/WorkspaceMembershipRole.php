<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

enum WorkspaceMembershipRole: string
{
    /** Never stored on a membership: the owner is workspace.owner_id. */
    case OWNER = 'owner';
    case ADMIN = 'admin';
    case CREATOR = 'creator';
    case LEARNER = 'learner';

    /** The seat it takes, as Claude Team (décision du 10/11): Creator, or Learner for a learner. */
    public function takesCreatorSeat(): bool
    {
        return $this !== self::LEARNER;
    }

    public function canManage(): bool
    {
        return $this === self::OWNER || $this === self::ADMIN;
    }

    /** Only the owner names the admins; nobody grants or takes ownership this way. */
    public function outranks(self $role): bool
    {
        return match ($this) {
            self::OWNER => $role !== self::OWNER,
            self::ADMIN => $role === self::CREATOR || $role === self::LEARNER,
            default => false,
        };
    }
}

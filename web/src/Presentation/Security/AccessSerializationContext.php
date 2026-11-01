<?php

declare(strict_types=1);

namespace Presentation\Security;

use User\Domain\Entities\UserEntity;

final class AccessSerializationContext
{
    private static ?UserEntity $viewer = null;

    public static function set(?UserEntity $viewer): void
    {
        self::$viewer = $viewer;
    }

    public static function viewer(): ?UserEntity
    {
        return self::$viewer;
    }

    public static function clear(): void
    {
        self::$viewer = null;
    }
}

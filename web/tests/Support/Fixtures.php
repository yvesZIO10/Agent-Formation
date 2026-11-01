<?php

declare(strict_types=1);

namespace Tests\Support;

use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class Fixtures
{
    /**
     * @return array{0:UserEntity,1:WorkspaceEntity}
     */
    public static function userAndWorkspace(): array
    {
        $user = new UserEntity(
            new Email('fixture@example.test'),
            new FirstName('Fixture'),
            new LastName('Tester')
        );

        return [$user, $user->getCurrentWorkspace()];
    }
}

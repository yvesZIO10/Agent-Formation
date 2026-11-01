<?php

declare(strict_types=1);

namespace User\Application\CommandHandlers;

use User\Application\Commands\ProvisionMicrosoftManagedUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;

final class ProvisionMicrosoftManagedUserCommandHandler
{
    public function __construct(private UserRepositoryInterface $users)
    {
    }

    public function handle(ProvisionMicrosoftManagedUserCommand $command): UserEntity
    {
        $user = UserEntity::microsoftManaged($command->firstName, $command->lastName);
        $this->users->add($user);
        return $user;
    }
}

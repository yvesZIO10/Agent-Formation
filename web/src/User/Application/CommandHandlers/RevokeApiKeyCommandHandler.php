<?php

declare(strict_types=1);

namespace User\Application\CommandHandlers;

use User\Application\Commands\RevokeApiKeyCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;

class RevokeApiKeyCommandHandler
{
    public function __construct(
        private UserRepositoryInterface $repo
    ) {
    }

    /**
     * @throws UserNotFoundException
     */
    public function handle(RevokeApiKeyCommand $cmd): UserEntity
    {
        $user = $cmd->id instanceof UserEntity
            ? $cmd->id
            : $this->repo->ofUniqueKey($cmd->id);

        $user->revokeApiKey();

        return $user;
    }
}

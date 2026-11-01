<?php

declare(strict_types=1);

namespace User\Application\CommandHandlers;

use User\Application\Commands\BasicAuthCommand;
use User\Application\Services\PasswordVerificationDecoy;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\Repositories\UserRepositoryInterface;

class BasicAuthCommandHandler
{
    public function __construct(
        private UserRepositoryInterface $repo,
        private PasswordVerificationDecoy $decoy,
    ) {
    }

    /**
     * @throws UserNotFoundException
     * @throws InvalidPasswordException
     */
    public function handle(BasicAuthCommand $cmd): UserEntity
    {
        $user = $this->repo->ofEmail($cmd->email);

        // An account without a password (Microsoft sign-in only) pays the same
        // comparison as any other, so the answer time does not tell which
        // accounts have one (C2-19). The decoy is cached per server, not per
        // request: an entity-level static would be recomputed by every PHP-FPM
        // request and make these accounts twice as slow instead.
        if (!$user->hasPassword()) {
            $this->decoy->verify((string) $cmd->password->value);
        }

        $user->verifyPassword($cmd->password);

        return $user;
    }
}

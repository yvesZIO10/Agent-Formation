<?php

declare(strict_types=1);

namespace User\Application\CommandHandlers;

use User\Application\Commands\DeleteUserCommand;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Application\Privacy\PrivacyErasureReceipt;
use User\Domain\Exceptions\AccountDeletionBlockedException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class DeleteUserCommandHandler
{
    public function __construct(
        private UserRepositoryInterface $repo,
        private PrivacyErasureOrchestratorInterface $orchestrator,
    ) {
    }

    /**
     * @throws UserNotFoundException
     */
    public function handle(DeleteUserCommand $cmd): PrivacyErasureReceipt
    {
        $user = $this->repo->ofUniqueKey($cmd->id);

        /** @var WorkspaceEntity $workspace */
        foreach ($user->getOwnedWorkspaces() as $workspace) {
            foreach ($workspace->getUsers() as $_member) {
                throw new AccountDeletionBlockedException(
                    'Transfer or remove all workspace members before deleting this account.'
                );
            }
        }

        return $this->orchestrator->eraseImmediately(
            $user,
            $cmd->actor,
            $cmd->actor === null ? 'system' : 'admin',
        );
    }
}

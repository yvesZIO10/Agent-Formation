<?php

declare(strict_types=1);

namespace User\Application\CommandHandlers;

use User\Application\Commands\DeleteAccountCommand;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Application\Privacy\PrivacyErasureReceipt;
use User\Domain\Exceptions\AccountDeletionBlockedException;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\ValueObjects\Password;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

class DeleteAccountCommandHandler
{
    public function __construct(
        private PrivacyErasureOrchestratorInterface $orchestrator
    ) {
    }

    /**
     * @throws AccountDeletionBlockedException
     * @throws InvalidPasswordException
     */
    public function handle(DeleteAccountCommand $cmd): PrivacyErasureReceipt
    {
        $user = $cmd->user;

        if ($user->getRole() === Role::ADMIN) {
            throw new AccountDeletionBlockedException(
                'Admin accounts cannot be deleted through self-service.'
            );
        }

        if (!hash_equals('DELETE', strtoupper(trim($cmd->confirmation)))) {
            throw new AccountDeletionBlockedException(
                'Type DELETE to confirm the erasure request.'
            );
        }

        if ($user->hasPassword()) {
            if (!$cmd->password) {
                throw new InvalidPasswordException(
                    $user,
                    new Password(''),
                    InvalidPasswordException::TYPE_INCORRECT
                );
            }

            $user->verifyPassword($cmd->password);
        } elseif ($user->isMicrosoftManaged()) {
            throw new AccountDeletionBlockedException(
                'Microsoft-managed account deletion requires the enterprise removal workflow.',
            );
        } elseif (
            $cmd->emailConfirmation === null
            || !hash_equals(
                strtolower($user->requireContactEmail()->value),
                strtolower(trim($cmd->emailConfirmation))
            )
        ) {
            throw new AccountDeletionBlockedException(
                'Confirm the account email before requesting erasure.'
            );
        }

        /** @var WorkspaceEntity $ws */
        foreach ($user->getOwnedWorkspaces() as $ws) {
            foreach ($ws->getUsers() as $_member) {
                throw new AccountDeletionBlockedException(
                    'Transfer or remove all workspace members before deleting your account.'
                );
            }
        }

        return $this->orchestrator->eraseImmediately($user);
    }
}

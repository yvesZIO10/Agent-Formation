<?php

declare(strict_types=1);

namespace User\Application\Commands;

use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Application\CommandHandlers\DeleteAccountCommandHandler;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Password;

#[Handler(DeleteAccountCommandHandler::class)]
class DeleteAccountCommand
{
    public UserEntity $user;
    public ?Password $password = null;
    public string $confirmation;
    public ?string $emailConfirmation;

    public function __construct(
        UserEntity $user,
        ?string $password = null,
        string $confirmation = '',
        ?string $emailConfirmation = null,
    ) {
        $this->user = $user;
        $this->confirmation = $confirmation;
        $this->emailConfirmation = $emailConfirmation;

        if ($password !== null) {
            $this->password = new Password($password);
        }
    }
}

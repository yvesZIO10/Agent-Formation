<?php

declare(strict_types=1);

namespace User\Application\CommandHandlers;

use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\I18n\LocaleSettings;
use User\Application\Commands\CreateUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Events\UserCreatedEvent;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\Exceptions\EmailTakenException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Language;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceKind;
use User\Infrastructure\Services\EmailChecker;

class CreateUserCommandHandler
{
    public function __construct(
        private UserRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,
        private EmailChecker $service,
        private ?LocaleSettings $locales = null,
    ) {
    }

    /**
     * @throws EmailTakenException
     */
    public function handle(CreateUserCommand $cmd): UserEntity
    {
        // A verified address is known to be read: the disposable filter has
        // nothing to add, and would refuse an invited one (example.com) outright.
        if (!$cmd->isEmailVerified?->value && !$this->service->isValid($cmd->email)) {
            throw new EmailTakenException($cmd->email);
        }

        $user = new UserEntity(
            email: $cmd->email,
            firstName: $cmd->firstName,
            lastName: $cmd->lastName,
            accountOrigin: $cmd->buyer ? AccountOrigin::BUYER : AccountOrigin::LOCAL,
        );

        if ($cmd->password) {
            $user->setPassword($cmd->password);
        }

        if ($cmd->phoneNumber) {
            $user->setPhoneNumber($cmd->phoneNumber);
        }

        if ($cmd->language) {
            $user->setLanguage($cmd->language);
        } elseif ($this->locales) {
            // SSO and the installer give no language: the account speaks the
            // platform language, not the en-US entity default.
            $user->setLanguage(new Language($this->locales->default()));
        }

        if ($cmd->ip) {
            $user->setIp($cmd->ip);
        }

        if ($cmd->countryCode) {
            $user->setCountryCode($cmd->countryCode);
        }

        if ($cmd->cityName) {
            $user->setCityName($cmd->cityName);
        }

        if ($cmd->role) {
            $user->setRole($cmd->role);
        }

        if ($cmd->status) {
            $user->setStatus($cmd->status);
        }

        if ($cmd->workspaceCap) {
            $user->setWorkspaceCap($cmd->workspaceCap);
        }

        if (
            $cmd->isEmailVerified !== null
            && $cmd->isEmailVerified->value
        ) {
            $token = $user->getEmailVerificationToken();
            $user->verifyEmail($token);
        }

        if ($cmd->workspaceName !== null && $user->getCurrentWorkspace() !== null) {
            $user->getCurrentWorkspace()
                ->setName(new Name($cmd->workspaceName))
                ->classifyAs(WorkspaceKind::SHARED);
        }

        $this->repo->add($user);

        // Dispatch the user created event
        $event = new UserCreatedEvent($user);
        $this->dispatcher->dispatch($event);

        return $user;
    }
}

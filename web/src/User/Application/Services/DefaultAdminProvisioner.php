<?php

declare(strict_types=1);

namespace User\Application\Services;

use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Application\Commands\CreateUserCommand;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\Services\PasswordPolicy;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

/**
 * Creates the initial administrator account from environment variables.
 *
 * The provisioning is create-only: an existing account is never modified,
 * so restarting a container cannot reset a password or elevate a role.
 */
final class DefaultAdminProvisioner
{
    public const MIN_PASSWORD_LENGTH = PasswordPolicy::MIN_LENGTH;
    public const PRODUCTION_MIN_PASSWORD_LENGTH = PasswordPolicy::PRODUCTION_MIN_LENGTH;

    public function __construct(
        private UserRepositoryInterface $users,
        private Dispatcher $dispatcher,
        private PasswordPolicy $policy = new PasswordPolicy(),
    ) {
    }

    /**
     * @throws DefaultAdminConfigurationException
     */
    public function provision(
        string $environment,
        ?string $email,
        ?string $password,
        ?string $firstName,
        ?string $lastName,
    ): DefaultAdminProvisioningOutcome {
        $email = trim((string) $email);

        if ($email === '') {
            return DefaultAdminProvisioningOutcome::SKIPPED;
        }

        try {
            $emailValue = new Email($email);
        } catch (Throwable) {
            throw new DefaultAdminConfigurationException(
                'ADMIN_EMAIL is not a valid email address.'
            );
        }

        // The account is looked up first (C2-03): once it exists, the
        // password is no longer needed, so removing ADMIN_PASSWORD from the
        // environment must not stop the application from starting.
        try {
            $this->users->ofEmail($emailValue);

            return DefaultAdminProvisioningOutcome::ALREADY_EXISTS;
        } catch (UserNotFoundException) {
            // The account does not exist yet: create it below.
        }

        $this->assertValidConfiguration(
            $environment,
            $email,
            (string) $password,
            trim((string) $firstName),
            trim((string) $lastName),
        );

        $command = new CreateUserCommand(
            $email,
            trim((string) $firstName),
            trim((string) $lastName),
        );
        $command->setPassword((string) $password);
        $command->setRole(Role::ADMIN->value);
        $command->setStatus(Status::ACTIVE->value);
        $command->setIsEmailVerified(true);

        $this->dispatcher->dispatch($command);

        return DefaultAdminProvisioningOutcome::CREATED;
    }

    /**
     * @throws DefaultAdminConfigurationException
     */
    private function assertValidConfiguration(
        string $environment,
        string $email,
        string $password,
        string $firstName,
        string $lastName,
    ): void {
        if ($firstName === '' || $lastName === '') {
            throw new DefaultAdminConfigurationException(
                'ADMIN_FIRST_NAME and ADMIN_LAST_NAME are required when ADMIN_EMAIL is set.'
            );
        }

        if ($password === '') {
            throw new DefaultAdminConfigurationException(
                'ADMIN_PASSWORD is required when ADMIN_EMAIL is set.'
            );
        }

        // The same rules as every other password of the application
        // (C2-03): length by environment, not the e-mail, not a common
        // password. The message never repeats the password.
        $isProduction = $environment === 'prod';
        $violation = $this->policy->violation(
            $password,
            $isProduction ? $email : null,
            $isProduction ? PasswordPolicy::PRODUCTION_MIN_LENGTH : PasswordPolicy::MIN_LENGTH,
        );
        if ($violation !== null) {
            throw new DefaultAdminConfigurationException('ADMIN_PASSWORD is refused: ' . $violation);
        }
    }
}

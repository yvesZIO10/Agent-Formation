<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\CreateUserCommand;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Email;
use User\Infrastructure\SSO\Exceptions\AccountLinkRequiresReauthenticationException;
use User\Infrastructure\SSO\Exceptions\UnverifiedProviderEmailException;

final class FederatedIdentityService
{
    public function __construct(
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Resolves a provider identity without ever treating an email address as
     * the identity key. An existing email requires an explicit link flow.
     *
     * @param array<string,mixed> $params
     */
    public function resolve(
        string $provider,
        FederatedIdentityProfile $profile,
        OAuthTransaction $transaction,
        array $params = [],
    ): UserEntity {
        if ($transaction->provider !== $provider) {
            throw new InvalidArgumentException('OAuth provider binding mismatch.');
        }
        $this->assertProfile($provider, $profile);

        return $this->em->wrapInTransaction(function () use (
            $provider,
            $profile,
            $transaction,
            $params,
        ): UserEntity {
            $repository = $this->em->getRepository(FederatedIdentityEntity::class);
            $identity = $repository->findOneBy([
                'provider' => $provider,
                'subject' => $profile->subject,
            ]);

            if ($identity instanceof FederatedIdentityEntity) {
                $user = $identity->getUser();
                if (
                    $transaction->linkUserId !== null
                    && !$user->getId()->equals($transaction->linkUserId)
                ) {
                    throw new AccountLinkRequiresReauthenticationException(
                        'This provider identity is linked to another account.'
                    );
                }
                $identity->touch($profile->email);
                return $user;
            }

            // A new link or a new account takes the provider's word for the
            // address: only a verified one, never a mere contact hint.
            if (!$profile->emailVerified) {
                throw new UnverifiedProviderEmailException(
                    'The identity provider did not verify the email address.'
                );
            }
            $email = new Email($profile->email);

            if ($transaction->linkUserId !== null) {
                /** @var UserEntity $user */
                $user = $this->dispatcher->dispatch(
                    new ReadUserCommand($transaction->linkUserId)
                );
            } else {
                try {
                    $this->dispatcher->dispatch(
                        new ReadUserCommand($email)
                    );
                    throw new AccountLinkRequiresReauthenticationException(
                        'An existing account must be reauthenticated before linking.'
                    );
                } catch (UserNotFoundException) {
                    if (($params['registration_allowed'] ?? true) !== true) {
                        throw new AccountLinkRequiresReauthenticationException(
                            'Registration through this identity provider is disabled.'
                        );
                    }
                    $user = $this->createUser($profile, $params);
                }
            }

            $this->em->persist(new FederatedIdentityEntity(
                $provider,
                $profile->subject,
                $user,
                $profile->email,
            ));

            return $user;
        });
    }

    /** @param array<string,mixed> $params */
    private function createUser(
        FederatedIdentityProfile $profile,
        array $params,
    ): UserEntity {
        $command = new CreateUserCommand(
            $profile->email,
            $profile->firstName,
            $profile->lastName,
        );
        $command->setIsEmailVerified($profile->emailVerified);

        if (isset($params['ip']) && is_string($params['ip'])) {
            $command->setIp($params['ip']);
        }
        if (isset($params['country_code']) && is_string($params['country_code'])) {
            $command->setCountryCode($params['country_code']);
        }
        if (isset($params['city_name']) && is_string($params['city_name'])) {
            $command->setCityName($params['city_name']);
        }

        /** @var UserEntity $user */
        $user = $this->dispatcher->dispatch($command);
        return $user;
    }

    private function assertProfile(
        string $provider,
        FederatedIdentityProfile $profile,
    ): void {
        // Entra verifies tid/oid but not the e-mail: an identity already linked
        // by its subject still signs in, nothing new is linked or created
        // from an unverified address (see resolve()).
        if (!$profile->emailVerified && $provider !== 'microsoft') {
            throw new UnverifiedProviderEmailException(
                'The identity provider did not verify the email address.'
            );
        }
        if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $provider)) {
            throw new InvalidArgumentException('Invalid identity provider.');
        }
        if (
            trim($profile->subject) === ''
            || strlen($profile->subject) > 255
            || trim($profile->firstName) === ''
            || trim($profile->lastName) === ''
        ) {
            throw new InvalidArgumentException('Incomplete provider identity.');
        }
        // Absent from some Entra tokens: then only an existing link can sign in.
        if ($profile->email !== '') {
            new Email($profile->email);
        }
    }
}

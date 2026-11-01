<?php

declare(strict_types=1);

namespace Workspace\Infrastructure;

use Application;
use Easy\Container\Attributes\Inject;
use Override;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Shared\Infrastructure\BootstrapperInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Infrastructure\Repositories\DoctrineOrm\WorkspaceRepository;
use Workspace\Infrastructure\Security\ByokSecretCipher;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;
use Workspace\Infrastructure\Security\KeyEncryptionKeyProviderInterface;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Infrastructure\Repositories\DoctrineOrm\WorkspaceMembershipRepository;

class WorkspaceModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ContainerInterface $container,
        #[Inject('config.environment')]
        private string $environment = 'install',
        #[Inject('config.security.byok_kek_provider_class')]
        private string $keyProviderClass = EnvironmentKeyEncryptionKeyProvider::class,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementations
        $this->app->set(
            WorkspaceRepositoryInterface::class,
            WorkspaceRepository::class
        );
        $this->app->set(
            WorkspaceMembershipRepositoryInterface::class,
            WorkspaceMembershipRepository::class,
        );

        if (
            !class_exists($this->keyProviderClass)
            || !is_a(
                $this->keyProviderClass,
                KeyEncryptionKeyProviderInterface::class,
                true,
            )
        ) {
            throw new RuntimeException('The BYOK KEK provider is invalid.');
        }

        $this->app->set(
            KeyEncryptionKeyProviderInterface::class,
            $this->keyProviderClass,
        );

        if (strtolower($this->environment) === 'prod') {
            // Production cannot boot with BYOK cryptography missing or invalid.
            $this->container->get(ByokSecretCipher::class)->assertReady();
        }
    }
}

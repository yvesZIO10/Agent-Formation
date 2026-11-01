<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Bootstrappers;

use Application;
use Doctrine\DBAL\Tools\Console\ConnectionProvider;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Console\EntityManagerProvider;
use Doctrine\ORM\Tools\Console\EntityManagerProvider\ConnectionFromManagerProvider;
use Doctrine\ORM\Tools\Console\EntityManagerProvider\SingleManagerProvider;
use Easy\Container\Attributes\Inject;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Migrations\MigrationDependencyFactory;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\CommandLoader\ContainerCommandLoader;
use Throwable;

class ConsoleBootstrapper implements BootstrapperInterface
{
    /**
     * Commands that work without a database.
     *
     * Packaging a release means building the locale catalogs on a machine that
     * has no database at all, and everything these touch is on disk. The rest
     * of the console needs an EntityManager and is only registered when one
     * can be built.
     */
    private const WITHOUT_DATABASE = [
        'app:locale:extract',
        'app:locale:translate',
        'app:locale:build',
    ];

    /**
     * @param ContainerInterface $container
     * @param Application $app
     * @param string $rootDir
     * @return void
     */
    public function __construct(
        private ContainerInterface $container,
        private Application $app,
        #[Inject('config.dirs.root')]
        private string $rootDir
    ) {
    }

    /** @inheritDoc */
    public function bootstrap(): void
    {
        try {
            /** @var EntityManagerInterface $em */
            $em = $this->container->get(EntityManagerInterface::class);
        } catch (Throwable) {
            $em = null;
        }

        $commands = require $this->rootDir . '/config/commands.php';

        if ($em) {
            $emp = new SingleManagerProvider($em);
            $cp = new ConnectionFromManagerProvider($emp);

            $df = MigrationDependencyFactory::create($this->rootDir, $em);

            $this->app
                ->set(EntityManagerProvider::class, $emp)
                ->set(ConnectionProvider::class, $cp)
                ->set(DependencyFactory::class, $df);
        } else {
            $commands = array_intersect_key(
                $commands,
                array_flip(self::WITHOUT_DATABASE)
            );
        }

        $commandLoader = new ContainerCommandLoader(
            $this->container,
            $commands
        );

        $app = new ConsoleApplication('Console');
        $app->setCommandLoader($commandLoader);

        $this->app->set(ConsoleApplication::class, $app);
    }
}

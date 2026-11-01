<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Application;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;

final class DoctrineConnectionBindingTest extends TestCase
{
    public function testBindsConnectionAndResolvesSecurityAuditTrail(): void
    {
        $previous = [
            'DB_DRIVER' => $_ENV['DB_DRIVER'] ?? null,
            'SQLITE_PATH' => $_ENV['SQLITE_PATH'] ?? null,
        ];
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';

        try {
            $container = new Container();
            $application = new Application($container, true);
            $bootstrapper = new DoctrineBootstrapper(
                $application,
                $this->createMock(CacheItemPoolInterface::class),
                dirname(__DIR__, 3) . '/src',
                sys_get_temp_dir(),
                true,
                false,
            );
            $bootstrapper->bootstrap();
            $firstConnection = $container->get(Connection::class);

            // The DBAL type registry is process-global, so a second
            // initialization must remain safe in workers and test suites.
            $bootstrapper->bootstrap();

            $entityManager = $container->get(EntityManagerInterface::class);
            $connection = $container->get(Connection::class);
            self::assertSame($entityManager->getConnection(), $connection);
            self::assertInstanceOf(
                SecurityAuditTrail::class,
                $container->get(SecurityAuditTrail::class)
            );
            $firstConnection->close();
            $connection->close();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $value;
                }
            }
        }
    }
}

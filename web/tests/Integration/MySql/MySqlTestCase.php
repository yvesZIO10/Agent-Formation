<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Base of the MySQL integration tests (US-058). Each test runs against the
 * migrated MySQL schema, inside a transaction rolled back afterwards, with
 * its own entity manager: nothing is left in the database.
 */
abstract class MySqlTestCase extends TestCase
{
    private static ?ContainerInterface $container = null;

    private ?EntityManagerInterface $entityManager = null;

    public static function useContainer(ContainerInterface $container): void
    {
        self::$container = $container;
    }

    protected function setUp(): void
    {
        $connection = $this->connection();
        self::assertInstanceOf(
            AbstractMySQLPlatform::class,
            $connection->getDatabasePlatform(),
            'The integration suite runs on MySQL only (DB_DRIVER=mysql).',
        );

        $connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->connection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        $this->entityManager = null;
    }

    protected function connection(): Connection
    {
        return $this->applicationEntityManager()->getConnection();
    }

    /** Entity manager of the current test, on the application's connection. */
    protected function entityManager(): EntityManagerInterface
    {
        if ($this->entityManager === null) {
            $application = $this->applicationEntityManager();
            $this->entityManager = new EntityManager(
                $application->getConnection(),
                $application->getConfiguration(),
                $application->getEventManager(),
            );
        }

        return $this->entityManager;
    }

    protected function service(string $identifier): mixed
    {
        return $this->container()->get($identifier);
    }

    private function applicationEntityManager(): EntityManagerInterface
    {
        return $this->container()->get(EntityManagerInterface::class);
    }

    private function container(): ContainerInterface
    {
        if (self::$container === null) {
            throw new LogicException('Run this suite with phpunit.mysql.xml.');
        }

        return self::$container;
    }
}

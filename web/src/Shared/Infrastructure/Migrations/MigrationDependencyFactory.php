<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Migrations;

use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds the Doctrine migrations dependency factory.
 *
 */
final class MigrationDependencyFactory
{
    public static function create(
        string $rootDir,
        EntityManagerInterface $em
    ): DependencyFactory {
        return DependencyFactory::fromEntityManager(
            new PhpFile($rootDir . '/config/migrations.php'),
            new ExistingEntityManager($em)
        );
    }
}

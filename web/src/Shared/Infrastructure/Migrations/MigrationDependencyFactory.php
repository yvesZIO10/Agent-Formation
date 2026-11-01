<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Migrations;

use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Version\Comparator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds the Doctrine migrations dependency factory.
 *
 * The console and the installer both run migrations, and both must order them
 * the same way — see MigrationComparator.
 */
final class MigrationDependencyFactory
{
    public static function create(
        string $rootDir,
        EntityManagerInterface $em
    ): DependencyFactory {
        $df = DependencyFactory::fromEntityManager(
            new PhpFile($rootDir . '/config/migrations.php'),
            new ExistingEntityManager($em)
        );

        $df->setService(Comparator::class, new MigrationComparator());

        return $df;
    }
}

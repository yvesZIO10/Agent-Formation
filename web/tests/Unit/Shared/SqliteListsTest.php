<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderRepository;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * On SQLite a binary id sent as text matches nothing: every folder list came
 * back empty (23/10). The ids now travel as binary and a page is one query.
 */
final class SqliteListsTest extends TestCase
{
    public function testAFolderListOnSqliteFindsItsFoldersPageByPage(): void
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: [dirname(__DIR__, 3) . '/src'], isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $workspace = $owner->getCurrentWorkspace();
        $em->persist($owner);
        $em->persist($workspace);
        $em->persist(new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $owner));
        $em->persist(new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Beta', $owner));
        $em->flush();
        $em->clear();

        $folders = (new WorkFolderRepository($em))
            ->filterByWorkspace($em->find(WorkspaceEntity::class, $workspace->getId()))
            ->filterNotTrashed()
            ->filterRoot()
            ->sortByName(SortDirection::ASC)
            ->setMaxResults(new MaxResults(1));

        self::assertSame(['Acme'], array_map(
            static fn (WorkFolderEntity $folder): string => $folder->getName(),
            iterator_to_array($folders, false),
        ));
    }
}

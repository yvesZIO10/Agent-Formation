<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Application;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Rag\Infrastructure\Repositories\DoctrineOrm\SharePointDocumentUserAccessRepository;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;

final class SharePointDocumentUserAccessRepositoryTest extends TestCase
{
    public function testDepartureDeletesOnlyTheUsersProofsInsideTheRequestedWorkspace(): void
    {
        $previous = array_intersect_key($_ENV, array_flip(['DB_DRIVER', 'SQLITE_PATH']));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';
        $em = null;
        try {
            $container = new Container();
            (new DoctrineBootstrapper(new Application($container, true),
                $this->createMock(CacheItemPoolInterface::class), dirname(__DIR__, 3) . '/src',
                sys_get_temp_dir(), true, false))->bootstrap();
            $em = $container->get(EntityManagerInterface::class);
            $db = $em->getConnection();
            $db->executeStatement('CREATE TABLE sharepoint_document_user_access (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL, user_id BLOB NOT NULL)');
            $workspace = new Id();
            $otherWorkspace = new Id();
            $user = new Id();
            $otherUser = new Id();
            foreach ([[$workspace, $user], [$workspace, $user], [$otherWorkspace, $user], [$workspace, $otherUser]] as [$rowWorkspace, $rowUser]) {
                $db->insert('sharepoint_document_user_access', [
                    'id' => (new Id())->getValue(),
                    'workspace_id' => $rowWorkspace->getValue(),
                    'user_id' => $rowUser->getValue(),
                ], ['id' => UuidBinaryType::NAME, 'workspace_id' => UuidBinaryType::NAME, 'user_id' => UuidBinaryType::NAME]);
            }
            $repository = new SharePointDocumentUserAccessRepository($em);
            $repository->deleteForUser($workspace, $user);
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM sharepoint_document_user_access'));
            foreach ([[$otherWorkspace, $user], [$workspace, $otherUser]] as [$rowWorkspace, $rowUser]) {
                self::assertSame(1, (int) $db->fetchOne(
                    'SELECT COUNT(*) FROM sharepoint_document_user_access WHERE workspace_id = ? AND user_id = ?',
                    [$rowWorkspace->getValue(), $rowUser->getValue()],
                    [UuidBinaryType::NAME, UuidBinaryType::NAME],
                ));
            }
            $repository->deleteForUser($workspace, $user);
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM sharepoint_document_user_access'), 'Repeated departure must remain scoped and idempotent.');
        } finally {
            $em?->close();
            unset($_ENV['DB_DRIVER'], $_ENV['SQLITE_PATH']);
            $_ENV = $previous + $_ENV;
        }
    }
}
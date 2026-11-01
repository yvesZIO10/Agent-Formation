<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Application;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagRemoteDocumentRepository;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;

final class RagRemoteDocumentRepositoryTest extends TestCase
{
    public function testExactProvenanceLookupCannotSelectAnotherVersionOrWorkspace(): void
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
            $db->executeStatement('PRAGMA foreign_keys = OFF');
            (new SchemaTool($em))->createSchema([$em->getClassMetadata(RagRemoteDocumentEntity::class)]);
            $workspace = new Id();
            $oldProvenance = new Id();
            $newProvenance = new Id();
            $document = new Id();
            $row = [
                'id' => $document->getValue(), 'workspace_id' => $workspace->getValue(),
                'assistant_id' => (new Id())->getValue(), 'binding_id' => (new Id())->getValue(),
                'provenance_id' => $oldProvenance->getValue(), 'provider_file_id' => 'opaque-file',
                'tenant_id' => '11111111-1111-4111-8111-111111111111', 'site_id' => 'site',
                'drive_id' => 'drive', 'item_id' => 'item', 'source_etag' => 'e1',
                'content_hash' => hash('sha256', 'fixture'), 'source_version' => 1,
                'acl_version' => 1, 'classification' => 'internal', 'status' => 'ready',
                'imported_at' => '2026-09-05 12:00:00', 'updated_at' => '2026-09-05 12:00:00',
            ];
            $types = array_fill_keys(['id', 'workspace_id', 'assistant_id', 'binding_id', 'provenance_id'], UuidBinaryType::NAME);
            $db->insert('rag_remote_document', $row, $types);
            $repository = new RagRemoteDocumentRepository($em);
            self::assertTrue($repository->findForProvenance($workspace, $oldProvenance)->getId()->equals($document));
            self::assertNull($repository->findForProvenance(new Id(), $oldProvenance));
            self::assertNull($repository->findForProvenance($workspace, $newProvenance));
            $db->executeStatement('UPDATE rag_remote_document SET provenance_id = ?, source_version = 2 WHERE id = ?',
                [$newProvenance->getValue(), $document->getValue()], [UuidBinaryType::NAME, UuidBinaryType::NAME]);
            $em->clear();
            self::assertNull($repository->findForProvenance($workspace, $oldProvenance));
            self::assertTrue($repository->findForProvenance($workspace, $newProvenance)->getId()->equals($document));
        } finally {
            $em?->close();
            unset($_ENV['DB_DRIVER'], $_ENV['SQLITE_PATH']);
            $_ENV = $previous + $_ENV;
        }
    }
}

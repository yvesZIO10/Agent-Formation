<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\{MissionDocumentCleanup, MissionPrivacyGuard};
use AgentWork\Infrastructure\Persistence\{MissionStore, AgentWorkSchema};
use Doctrine\DBAL\{DriverManager, ParameterType};
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\{Storage, ObjectKey, Url, Size};
use File\Infrastructure\FileService;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use PHPUnit\Framework\TestCase;
use User\Infrastructure\Privacy\{PrivacyGovernance, PrivacySubjectHasher};
final class DocumentCleanupRecoveryTest extends TestCase
{
    public function testStorageFailureRetainsDurableDeletionAfterDatabaseReferenceRemoval(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]); $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        foreach (['privacy_erasure_request', 'privacy_erasure_outbox', 'privacy_erasure_asset'] as $table) { $db->executeStatement("CREATE TABLE $table (id INT)"); }
        $db->executeStatement('CREATE TABLE privacy_legal_hold (subject_digest TEXT, is_active INT, expires_at TEXT)');
        $db->executeStatement('CREATE TABLE file (id BLOB PRIMARY KEY, storage TEXT, object_key TEXT)');
        $file = new FileEntity(new Storage('private'), new ObjectKey('missions/test/file.txt'), new Url(), new Size(4));
        $db->insert('file', ['id' => $file->getId()->getValue()->getBytes(), 'storage' => 'private', 'object_key' => 'missions/test/file.txt'], ['id' => ParameterType::BINARY]);
        $em = $this->createMock(EntityManagerInterface::class); $em->method('getConnection')->willReturn($db);
        $em->method('find')->willReturnCallback(fn ($class) => $class === FileEntity::class ? $file : null);
        $em->method('remove')->willReturnCallback(fn ($entity) => $db->delete('file', ['id' => $entity->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]));
        $calls = 0; $files = $this->createMock(FileService::class);
        $files->method('deleteRecordedObject')->willReturnCallback(function ($storage, $path) use (&$calls, $db): void {
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM file'));
            self::assertSame('private', $storage); self::assertSame('missions/test/file.txt', $path);
            if (++$calls === 1) { throw new \RuntimeException('simulated storage interruption'); }
        });
        $store = new MissionStore($db); $guard = new MissionPrivacyGuard($db, new PrivacyGovernance($em), new PrivacySubjectHasher('fixture-key'));
        $job = $store->create('privacy_document_delete', 'ws', 'owner', 'delete', ['document_id' => (string) \Ramsey\Uuid\Uuid::uuid7(), 'subject_digests' => [], 'files' => [(string) $file->getId()]]);
        $service = new MissionDocumentCleanup($store, $em, $this->createMock(LibraryItemRepositoryInterface::class), $files, $guard);
        $service->dispatch(); $pending = $store->get($job['id']);
        self::assertSame('pending', $pending['status']); self::assertCount(1, $pending['payload']['pending_objects']);
        $pending['next_at'] = 0; $store->save($pending); $service->dispatch();
        self::assertSame('done', $store->get($job['id'])['status']); self::assertSame([], $store->get($job['id'])['payload']['pending_objects']); self::assertSame(2, $calls);

        $legacy = $store->create('privacy_document_delete', 'ws', 'owner', 'legacy-orphan',
            ['document_id' => (string) \Ramsey\Uuid\Uuid::uuid7(), 'subject_digests' => []]);
        $service->dispatch();
        $legacy = $store->get($legacy['id']);
        self::assertSame('blocked', $legacy['status']);
        self::assertSame('privacy_orphan_provenance_review_required', $legacy['payload']['error']);
    }
}

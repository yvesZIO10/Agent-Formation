<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagProviderOperation;
use Rag\Application\Security\SharePointAccessWarmupService;
use Rag\Application\Security\SharePointEffectiveAccessService;
use Rag\Application\Services\ManagedRagReconciliationService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagOperationType;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagMaintenanceCursorRepository;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class RagMaintenancePaginationTest extends TestCase
{
    public function testCursorSurvivesRepositoryRestartAndNeverOverwritesProviderOptions(): void
    {
        $em = $this->cursorEntityManager();
        $first = new RagMaintenanceCursorRepository($em);
        self::assertNull($first->after('rag_reconcile'));
        $id = new Id();
        $first->advance('rag_reconcile', $id);
        $second = new RagMaintenanceCursorRepository($em);
        self::assertTrue($second->after('rag_reconcile')->equals($id));
        $second->advance('rag_reconcile', null);
        self::assertNull($first->after('rag_reconcile'));
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM "option"'));
        $this->expectException(\InvalidArgumentException::class);
        $first->advance('pinecone', $id);
    }

    public function testSixtyOneBusyWorkspacesAreVisitedAcrossRestartsAndThenWrap(): void
    {
        $previous = getenv('PINECONE_GLOBAL_ENABLED');
        putenv('PINECONE_GLOBAL_ENABLED=true');
        try {
            $items = [];
            $operationsByWorkspace = [];
            for ($i = 0; $i < 61; $i++) {
                $connection = new RagWorkspaceConnectionEntity($this->workspace($i));
                $connection->configure(true);
                $items[] = $connection;
                $assistant = new RagAssistantBindingEntity($connection, 'avw-pagination-' . $i, 'https://prod-1-data.ke.pinecone.io');
                $operation = new RagRemoteOperationEntity($assistant, RagOperationType::RECONCILE, 'pagination-busy-operation-' . $i);
                $operation->markProcessing('busy-operation');
                $operationsByWorkspace[(string) $connection->getWorkspace()->getId()] = $operation;
            }
            usort($items, static fn ($a, $b) => strcmp((string) $a->getId(), (string) $b->getId()));
            $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
            $connections->method('listEnabledAfter')->willReturnCallback(static fn ($after, $limit) => array_slice(array_values(array_filter($items, static fn ($item) => $after === null || strcmp((string) $item->getId(), (string) $after) > 0)), 0, $limit));
            $visited = [];
            $operations = $this->createMock(RagRemoteOperationRepositoryInterface::class);
            $operations->method('findDueForWorkspace')->willReturnCallback(static function ($workspace) use (&$visited, $operationsByWorkspace) { $visited[] = (string) $workspace; return [$operationsByWorkspace[(string) $workspace]]; });
            $provider = $this->createMock(ManagedRagProviderInterface::class);
            $provider->method('describeOperation')->willReturn(new RagProviderOperation('busy-operation', 'reconcile', 'processing'));
            $cursorEm = $this->cursorEntityManager();
            $service = fn () => new ManagedRagReconciliationService($provider, $connections, $operations, $this->createMock(RagUsageMetricRepositoryInterface::class), new OpaqueRagReferenceService(true), $this->createMock(EntityManagerInterface::class), new RagMaintenanceCursorRepository($cursorEm));
            self::assertSame(50, $service()->reconcileAll());
            self::assertSame(11, $service()->reconcileAll());
            self::assertCount(61, array_unique($visited), 'Workspaces after the first page must run even while every earlier workspace remains busy.');
            self::assertSame(50, $service()->reconcileAll());
            self::assertSame($visited[0], $visited[61], 'The keyset cursor must wrap after reaching the last workspace.');
        } finally {
            $previous === false ? putenv('PINECONE_GLOBAL_ENABLED') : putenv('PINECONE_GLOBAL_ENABLED=' . $previous);
        }
    }

    public function testWarmupAdvancesBeyondTwentyConnectionsEvenWithNoEligibleIdentity(): void
    {
        $items = [];
        for ($i = 0; $i < 21; $i++) {
            $item = new MicrosoftTenantConnectionEntity($this->workspace($i), new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
            $item->activate();
            $items[] = $item;
        }
        usort($items, static fn ($a, $b) => strcmp((string) $a->getId(), (string) $b->getId()));
        $connections = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('listActiveAfter')->willReturnCallback(static fn ($after, $limit) => array_slice(array_values(array_filter($items, static fn ($item) => $after === null || strcmp((string) $item->getId(), (string) $after) > 0)), 0, $limit));
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('listForWorkspaceConnection')->willReturn([]);
        $visited = [];
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('findReadyForWorkspace')->willReturnCallback(static function ($workspace) use (&$visited) { $visited[] = (string) $workspace; return []; });
        $access = (new \ReflectionClass(SharePointEffectiveAccessService::class))->newInstanceWithoutConstructor();
        $cursorEm = $this->cursorEntityManager();
        $service = fn () => new SharePointAccessWarmupService($connections, $identities, $documents, $access, new RagMaintenanceCursorRepository($cursorEm));
        self::assertSame(0, $service()->warm(1));
        self::assertCount(20, $visited);
        self::assertSame(0, $service()->warm(1));
        self::assertCount(21, array_unique($visited));
        $service()->warm(1);
        self::assertSame($visited[0], $visited[21]);
    }

    private function cursorEntityManager(): EntityManagerInterface
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE "option" (id BLOB PRIMARY KEY, "key" VARCHAR(255) UNIQUE NOT NULL, value TEXT, created_at DATETIME NOT NULL, updated_at DATETIME)');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        return $em;
    }

    private function workspace(int $index): \Workspace\Domain\Entities\WorkspaceEntity
    {
        return (new UserEntity(new Email('pagination-' . $index . '@example.test'), new FirstName('Page'), new LastName('Test')))->createWorkspace(new Name('Page ' . $index));
    }
}

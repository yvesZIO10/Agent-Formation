<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Services\RagDataLifecycleService;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagAssistantStatus;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Tests\Support\FakeManagedRagProvider;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Application\CommandHandlers\DeleteWorkspaceCommandHandler;
use Workspace\Application\Commands\DeleteWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Events\WorkspaceDeletingEvent;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\Name;

final class RagDataLifecycleServiceTest extends TestCase
{
    public function testWorkspaceDeletionRequestsAssistantDeletionThenRevokesLocally(): void
    {
        [$workspace, $connection, $assistant] = $this->scope();
        $provider = new FakeManagedRagProvider((string) $workspace->getId());
        $provider->expectAssistant(new RagAssistantReference(
            'pinecone',
            $assistant->getAssistantName(),
            $assistant->getDataHost(),
            $assistant->getRegion(),
            $assistant->getStatus()->value,
        ));
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('findForWorkspace')->willReturn($assistant);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $service = new RagDataLifecycleService(
            $provider,
            $connections,
            $assistants,
            $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class),
            $em,
        );

        $service->deleteWorkspaceData($workspace);

        self::assertSame(1, $provider->getAssistantDeleteCalls());
        self::assertSame(RagConnectionStatus::REVOKED, $connection->getStatus());
        self::assertFalse($connection->isEnabled());
        self::assertSame(RagAssistantStatus::DELETING, $assistant->getStatus());
    }

    public function testLocalWorkspaceRemovalDoesNotStartBeforeExternalDeletionAcknowledges(): void
    {
        [$workspace] = $this->scope();
        $repository = $this->createMock(WorkspaceRepositoryInterface::class);
        $repository->expects(self::never())->method('remove');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (object $event): object {
                self::assertInstanceOf(WorkspaceDeletingEvent::class, $event);
                throw new \RuntimeException('PINECONE_DELETE_NOT_ACKNOWLEDGED');
            },
        );
        $handler = new DeleteWorkspaceCommandHandler($repository, $dispatcher);

        $this->expectExceptionMessage('PINECONE_DELETE_NOT_ACKNOWLEDGED');
        $handler->handle(new DeleteWorkspaceCommand($workspace));
    }

    public function testEnterpriseRemovalTargetsOnlyWorkspacesWithMatchingLocalTenantProvenance(): void
    {
        [$workspaceA, $connectionA, $assistantA] = $this->scope('a');
        [$workspaceB, $connectionB] = $this->scope('b');
        $provider = new FakeManagedRagProvider((string) $workspaceA->getId());
        $provider->expectAssistant(new RagAssistantReference(
            'pinecone',
            $assistantA->getAssistantName(),
            $assistantA->getDataHost(),
            $assistantA->getRegion(),
            $assistantA->getStatus()->value,
        ));
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('listAll')->willReturn([$connectionA, $connectionB]);
        $connections->method('findForWorkspace')->willReturnCallback(
            static fn ($id) => $id->equals($workspaceA->getId()) ? $connectionA : $connectionB,
        );
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('findForWorkspace')->willReturn($assistantA);
        $tenants = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $tenants->method('listForWorkspace')->willReturnCallback(
            fn ($id) => $id->equals($workspaceA->getId())
                ? [new MicrosoftTenantConnectionEntity(
                    $workspaceA,
                    new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
                )]
                : [new MicrosoftTenantConnectionEntity(
                    $workspaceB,
                    new MicrosoftTenantId('22222222-2222-4222-8222-222222222222'),
                )],
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $service = new RagDataLifecycleService($provider, $connections, $assistants, $tenants, $em);

        self::assertSame(1, $service->deleteEnterpriseData('11111111-1111-4111-8111-111111111111'));
        self::assertSame(RagConnectionStatus::REVOKED, $connectionA->getStatus());
        self::assertTrue($connectionB->isEnabled());
        self::assertSame(1, $provider->getAssistantDeleteCalls());
    }

    public function testOversizedInstallationRefusesEnterprisePurgeBeforeAnyDeletion(): void
    {
        [$workspace, $connection] = $this->scope();
        $provider = $this->createMock(\Rag\Application\Contracts\ManagedRagProviderInterface::class);
        $provider->expects(self::never())->method('deleteAssistant');
        $provider->expects(self::never())->method('deleteFile');
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->expects(self::once())->method('listAll')->with(201)->willReturn(array_fill(0, 201, $connection));
        $connections->expects(self::never())->method('findForWorkspace');
        $tenants = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $tenants->expects(self::never())->method('listForWorkspace');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $service = new RagDataLifecycleService($provider, $connections, $this->createMock(RagAssistantBindingRepositoryInterface::class), $tenants, $em);
        $this->expectExceptionMessage('PINECONE_ENTERPRISE_PURGE_CAPACITY_EXCEEDED');
        $service->deleteEnterpriseData('11111111-1111-4111-8111-111111111111');
    }

    /** @return array{WorkspaceEntity,RagWorkspaceConnectionEntity,RagAssistantBindingEntity} */
    private function scope(string $suffix = 'default'): array
    {
        $actor = new UserEntity(
            new Email('lifecycle-' . $suffix . '@example.test'),
            new FirstName('Data'),
            new LastName('Owner'),
        );
        $workspace = $actor->createWorkspace(new Name('Lifecycle'));
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true, ['context_api' => true]);
        $assistant = new RagAssistantBindingEntity(
            $connection,
            'avw-opaque-lifecycle-' . $suffix,
            'https://prod-1-data.ke.pinecone.io',
        );
        $assistant->markReady();

        return [$workspace, $connection, $assistant];
    }
}

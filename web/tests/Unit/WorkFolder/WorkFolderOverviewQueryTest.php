<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use ArrayIterator;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderContactRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Application\Queries\WorkFolderOverviewQuery;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkFolderOverviewQueryTest extends TestCase
{
    public function testChildTaskCountsAndOpenTasksAreLoadedInBatches(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);
        $first = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Alpha', $user);
        $second = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Beta', $user);
        $first->setParent($client);
        $second->setParent($client);

        $firstTask = new WorkFolderTaskEntity(
            $first,
            'First task',
            Fixtures::document($workspace, $user, 'First task'),
            $user,
        );
        $secondTask = new WorkFolderTaskEntity(
            $second,
            'Second task',
            Fixtures::document($workspace, $user, 'Second task'),
            $user,
        );

        $folders = (new InMemoryWorkFolderRepository())
            ->add($client)
            ->add($first)
            ->add($second);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())
            ->method('filterByFolders')
            ->with(self::callback(static fn (array $folders): bool => count($folders) === 2))
            ->willReturnSelf();
        $tasks->expects(self::never())->method('filterByFolder');
        $tasks->method('open')->willReturnSelf();
        $tasks->method('withOverviewRelations')->willReturnSelf();
        $tasks->method('manualOrder')->willReturnSelf();
        $tasks->method('setMaxResults')->willReturnSelf();
        $tasks->method('getIterator')->willReturn(new ArrayIterator([$firstTask, $secondTask]));

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE work_folder_task (folder_id BLOB, status VARCHAR(32))');
        $connection->insert('work_folder_task', [
            'folder_id' => $first->getId()->getValue()->getBytes(),
            'status' => 'todo',
        ], ['folder_id' => ParameterType::BINARY]);
        $connection->insert('work_folder_task', [
            'folder_id' => $first->getId()->getValue()->getBytes(),
            'status' => 'done',
        ], ['folder_id' => ParameterType::BINARY]);
        $connection->insert('work_folder_task', [
            'folder_id' => $second->getId()->getValue()->getBytes(),
            'status' => 'in_progress',
        ], ['folder_id' => ParameterType::BINARY]);

        $overview = $this->query($folders, $tasks, $this->emptyLinks(), $connection)
            ->fetch($client, $user);

        self::assertCount(2, $overview->children->data);
        self::assertCount(2, $overview->childOpenTasks->data);
        self::assertSame(1, $overview->childOpenTaskCounts[(string) $first->getId()]);
        self::assertSame(1, $overview->childOpenTaskCounts[(string) $second->getId()]);
    }

    public function testTaskLinksUseOneGroupedRepositoryQuery(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Launch', $user);
        $firstTask = new WorkFolderTaskEntity(
            $project,
            'Copy',
            Fixtures::document($workspace, $user, 'Copy'),
            $user,
        );
        $secondTask = new WorkFolderTaskEntity(
            $project,
            'Design',
            Fixtures::document($workspace, $user, 'Design'),
            $user,
        );
        $tasks = (new InMemoryWorkFolderTaskRepository())
            ->add($firstTask)
            ->add($secondTask);

        $firstLink = (new WorkFolderLinkEntity(
            $project,
            WorkFolderLinkType::LIBRARY_ITEM,
            new Id(),
            $user,
        ))->setTask($firstTask);
        $secondLink = (new WorkFolderLinkEntity(
            $project,
            WorkFolderLinkType::SOURCE,
            new Id(),
            $user,
        ))->setTask($secondTask);

        $folderLinks = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $folderLinks->method('filterFolderLevel')->willReturnSelf();
        $folderLinks->method('setMaxResults')->willReturnSelf();
        $folderLinks->method('recentFirst')->willReturn(new ArrayIterator([]));

        $taskLinks = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $taskLinks->method('withOverviewRelations')->willReturnSelf();
        $taskLinks->method('recentFirst')->willReturn(new ArrayIterator([$firstLink, $secondLink]));

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($project)->willReturn($folderLinks);
        $links->expects(self::once())
            ->method('filterByTasks')
            ->with(self::callback(static fn (array $tasks): bool => count($tasks) === 2))
            ->willReturn($taskLinks);
        $links->expects(self::never())->method('filterByTask');

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $folders = (new InMemoryWorkFolderRepository())->add($project);
        $overview = $this->query($folders, $tasks, $links, $connection)
            ->fetch($project, $user);

        self::assertCount(2, $overview->tasks->data);
        self::assertSame([$firstLink], $overview->taskLinks[(string) $firstTask->getId()]);
        self::assertSame([$secondLink], $overview->taskLinks[(string) $secondTask->getId()]);
    }

    private function query(
        InMemoryWorkFolderRepository $folders,
        WorkFolderTaskRepositoryInterface $tasks,
        WorkFolderLinkRepositoryInterface $links,
        \Doctrine\DBAL\Connection $connection,
    ): WorkFolderOverviewQuery {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $projects = $this->createMock(VisualStudioProjectRepositoryInterface::class);
        $chainableMethods = [
            'filterByWorkspace',
            'filterByWorkFolder',
            'filterByUser',
            'filterByStatus',
            'sortByUpdated',
            'setMaxResults',
        ];
        foreach ($chainableMethods as $method) {
            $projects->method($method)->willReturnSelf();
        }
        $projects->method('getIterator')->willReturn(new ArrayIterator([]));

        return new WorkFolderOverviewQuery(
            $folders,
            new InMemoryWorkFolderItemRepository(),
            $links,
            new InMemoryWorkFolderContactRepository(),
            $tasks,
            $projects,
            $entityManager,
        );
    }

    private function emptyLinks(): WorkFolderLinkRepositoryInterface
    {
        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->method('filterByFolder')->willReturnSelf();
        $links->method('filterFolderLevel')->willReturnSelf();
        $links->method('setMaxResults')->willReturnSelf();
        $links->method('recentFirst')->willReturn(new ArrayIterator([]));

        return $links;
    }
}

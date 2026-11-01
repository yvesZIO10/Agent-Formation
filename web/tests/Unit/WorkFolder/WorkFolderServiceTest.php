<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkFolderServiceTest extends TestCase
{
    public function testProjectCanBeAttachedToClientFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderEntity $folder): bool =>
                    $folder->getType() === WorkFolderType::PROJECT
                    && $folder->getParent() === $client
                    && $folder->getName() === 'Website rebuild'
            ))
            ->willReturnSelf();
        $repo->expects(self::once())->method('flush');

        $folder = (new WorkFolderService($repo))->create(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $user,
            'Landing page and content refresh.',
            parent: $client
        );

        self::assertSame($client, $folder->getParent());
        self::assertSame('Landing page and content refresh.', $folder->getSummary());
    }

    public function testProjectCanBeCreatedWithoutParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderEntity $folder): bool =>
                    $folder->getType() === WorkFolderType::PROJECT
                    && $folder->getParent() === null
                    && $folder->getName() === 'Internal launch'
            ))
            ->willReturnSelf();
        $repo->expects(self::once())->method('flush');

        $folder = (new WorkFolderService($repo))->create(
            $workspace,
            WorkFolderType::PROJECT,
            'Internal launch',
            $user
        );

        self::assertNull($folder->getParent());
    }

    public function testClientCannotHaveParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $parent = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->expects(self::never())->method('add');

        $this->expectException(InvalidArgumentException::class);

        (new WorkFolderService($repo))->create(
            $workspace,
            WorkFolderType::CLIENT,
            'Nested client',
            $user,
            parent: $parent
        );
    }

    public function testAClientSitsInATeamAndItsFoldersKeepTheirClient(): void
    {
        // Trou n°7 : espace → BU → client → dossiers.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->method('add')->willReturnSelf();
        $service = new WorkFolderService($repo);

        $unit = $service->create($workspace, WorkFolderType::TEAM, 'Équipe Nord', $user);
        $client = $service->create($workspace, WorkFolderType::CLIENT, 'Acme', $user, parent: $unit);
        $shoot = $service->create($workspace, WorkFolderType::PROJECT, 'Shoot', $user, parent: $client);

        self::assertSame([$unit, $client], $shoot->getAncestors());
        self::assertSame($client, $shoot->getRootClient());
        self::assertNull($unit->getRootClient());
    }

    /** @dataProvider misplacedFolders */
    public function testATeamStaysAtTheTopAndAClientNeverSitsInAFolder(
        WorkFolderType $type,
        WorkFolderType $parentType,
    ): void {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $parent = new WorkFolderEntity($workspace, $parentType, 'Parent', $user);
        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->expects(self::never())->method('add');

        $this->expectException(InvalidArgumentException::class);
        (new WorkFolderService($repo))->create($workspace, $type, 'Misplaced', $user, parent: $parent);
    }

    /** @return iterable<string,array{WorkFolderType,WorkFolderType}> */
    public static function misplacedFolders(): iterable
    {
        yield 'team in a team' => [WorkFolderType::TEAM, WorkFolderType::TEAM];
        yield 'team in a client' => [WorkFolderType::TEAM, WorkFolderType::CLIENT];
        yield 'client in a project' => [WorkFolderType::CLIENT, WorkFolderType::PROJECT];
    }

    public function testSubfoldersNestWithoutLimitAndKeepTheirClient(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->method('add')->willReturnSelf();
        $service = new WorkFolderService($repo);

        $folder = $client;
        $path = [];
        foreach (['Campaign', 'Shoot', 'Rushes', 'Day 1', 'Camera A'] as $name) {
            $path[] = $folder;
            $folder = $service->create($workspace, WorkFolderType::PROJECT, $name, $user, parent: $folder);
        }

        self::assertSame($path, $folder->getAncestors());
        self::assertSame($client, $folder->getRootClient());
        self::assertSame($client, $client->getRootClient());
        self::assertSame([], $client->getAncestors());
    }

    public function testFolderInAnotherWorkspaceCannotBeTheParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $foreign = new WorkFolderEntity($otherWorkspace, WorkFolderType::PROJECT, 'Elsewhere', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->expects(self::never())->method('add');

        $this->expectException(InvalidArgumentException::class);

        (new WorkFolderService($repo))->create($workspace, WorkFolderType::PROJECT, 'Nested', $user, parent: $foreign);
    }

    public function testUnfiledBranchHasNoClient(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $unfiled = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Internal launch', $user);
        $child = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Drafts', $user))->setParent($unfiled);

        self::assertNull($child->getRootClient());
        self::assertSame([$unfiled], $child->getAncestors());
    }

}

<?php

declare(strict_types=1);

namespace Tests\Unit\VisualStudio;

use ArrayIterator;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\VisualStudio\ListVisualStudioProjectsRequestHandler;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ListVisualStudioProjectsRequestHandlerTest extends TestCase
{
    public function testFiltersProjectsByExistingWorkFolderRelation(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Launch', $user);
        $project = (new VisualStudioProjectEntity($workspace, $user, 'Launch canvas'))
            ->setWorkFolder($folder);

        $projects = $this->createMock(VisualStudioProjectRepositoryInterface::class);
        $projects->method('filterByWorkspace')->with($workspace)->willReturnSelf();
        $projects->method('filterByUser')->with($user)->willReturnSelf();
        $projects->expects(self::once())->method('filterByWorkFolder')->with($folder)->willReturnSelf();
        $projects->method('filterByStatus')->willReturnSelf();
        $projects->method('sortByUpdated')->willReturnSelf();
        $projects->method('setMaxResults')->willReturnSelf();
        $projects->method('getIterator')->willReturn(new ArrayIterator([$project]));

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->expects(self::once())
            ->method('ofId')
            ->with(self::callback(static fn (Id $id): bool => $id->equals($folder->getId())))
            ->willReturn($folder);

        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withQueryParams(['work_folder_id' => (string) $folder->getId()]);

        $response = (new ListVisualStudioProjectsRequestHandler($projects, null, $folders))
            ->handle($request);
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Launch canvas', $payload['data'][0]['title']);
        self::assertFalse($payload['has_more']);
        self::assertNull($payload['next_cursor']);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Resources\Api\WorkFolderContactResource;
use Presentation\Resources\Api\WorkFolderItemResource;
use Presentation\Resources\Api\WorkFolderLinkResource;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Queries\OverviewCollection;
use WorkFolder\Application\Queries\WorkFolderOverviewQuery;
use WorkFolder\Application\Services\WorkFolderLinkResolver;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/overview', method: RequestMethod::GET)]
final class ReadWorkFolderOverviewRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderOverviewQuery $overview,
        private WorkFolderLinkResolver $linkResolver,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder(
            $request,
            $this->folders,
            'id',
            Permission::WORK_FOLDER_READ,
        );
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $params = $request->getQueryParams();
        $limit = min(50, max(1, (int) ($params['limit'] ?? 20)));

        $folderIds = null;
        $visualProjectIds = null;
        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE && $this->accessScope !== null) {
            $folderIds = $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $workspace);
            $visualProjectIds = $this->accessScope->ids(
                ResourceType::VISUAL_STUDIO_PROJECT,
                $user,
                $workspace,
            );
        }

        $overview = $this->overview->fetch(
            $folder,
            $user,
            $limit,
            $visualProjectIds,
            $folderIds,
        );

        return new JsonResponse([
            'object' => 'work_folder_overview',
            'folder_id' => (string) $folder->getId(),
            'collections' => [
                'items' => $this->collection(
                    $overview->items,
                    static fn ($item): array => (new WorkFolderItemResource($item))->jsonSerialize(),
                ),
                'folder_links' => $this->collection(
                    $overview->folderLinks,
                    fn (WorkFolderLinkEntity $link): array => (new WorkFolderLinkResource(
                        $link,
                        $this->linkResolver->resolve($link, $user),
                    ))->jsonSerialize(),
                ),
                'children' => $this->collection(
                    $overview->children,
                    static fn ($child): array => [
                        ...(new WorkFolderResource($child))->jsonSerialize(),
                        'open_tasks_count' => $overview->childOpenTaskCounts[(string) $child->getId()] ?? 0,
                    ],
                ),
                'child_open_tasks' => $this->collection(
                    $overview->childOpenTasks,
                    static fn ($task): array => [
                        ...(new WorkFolderTaskResource($task, $user))->jsonSerialize(),
                        'work_folder_id' => (string) $task->getFolder()->getId(),
                        'work_folder_name' => $task->getFolder()->getName(),
                        'work_folder_href' => '/app/work-folders/' . $task->getFolder()->getId(),
                    ],
                ),
                'siblings' => $this->collection(
                    $overview->siblings,
                    static fn ($sibling): array => (new WorkFolderResource($sibling))->jsonSerialize(),
                ),
                'contacts' => $this->collection(
                    $overview->contacts,
                    static fn ($contact): array => (new WorkFolderContactResource($contact))->jsonSerialize(),
                ),
                'tasks' => $this->collection(
                    $overview->tasks,
                    function ($task) use ($overview, $user): array {
                        $links = array_map(
                            fn (WorkFolderLinkEntity $link): array => (new WorkFolderLinkResource(
                                $link,
                                $this->linkResolver->resolve($link, $user),
                            ))->jsonSerialize(),
                            $overview->taskLinks[(string) $task->getId()] ?? [],
                        );

                        return [
                            ...(new WorkFolderTaskResource($task, $user))->jsonSerialize(),
                            'links' => $links,
                        ];
                    },
                ),
                'visual_studio_projects' => $this->collection(
                    $overview->visualStudioProjects,
                    static fn ($project): array => (new VisualStudioProjectResource($project))->jsonSerialize(),
                ),
            ],
        ]);
    }

    /**
     * @param OverviewCollection<object> $collection
     * @param callable(object):array<string,mixed> $serializer
     * @return array{data:list<array<string,mixed>>,has_more:bool,next_cursor:?string}
     */
    private function collection(OverviewCollection $collection, callable $serializer): array
    {
        return [
            'data' => array_map($serializer, $collection->data),
            'has_more' => $collection->hasMore,
            'next_cursor' => $collection->nextCursor,
        ];
    }
}

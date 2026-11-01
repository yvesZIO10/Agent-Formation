<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\CollectionCursorPagination;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ListVisualStudioProjectsRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private VisualStudioProjectRepositoryInterface $projects,
        private ?AccessQueryScope $accessScope = null,
        private ?WorkFolderRepositoryInterface $folders = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $queryParams = $request->getQueryParams();
        $pagination = CollectionCursorPagination::fromParams($queryParams);
        $projects = $this->projects->filterByWorkspace($workspace);
        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE && $this->accessScope !== null) {
            $projects = $projects->filterById(
                $this->accessScope->ids(ResourceType::VISUAL_STUDIO_PROJECT, $user, $workspace),
            );
        } else {
            $projects = $projects->filterByUser($user);
        }

        if (isset($queryParams['work_folder_id']) && $queryParams['work_folder_id'] !== '') {
            $projects = $this->filterByWorkFolder(
                $projects,
                (string) $queryParams['work_folder_id'],
                $workspace,
                $user,
            );
        }

        $projects = $projects->filterByStatus(VisualStudioProjectEntity::STATUS_ACTIVE)
            ->sortByUpdated(SortDirection::DESC)
            ->setMaxResults(new MaxResults($pagination->fetchLimit()));

        $visibleProjects = [];
        foreach ($projects as $project) {
            $metadata = $project->getMetadata() ?? [];

            if (($metadata['document_type'] ?? null) === 'visual_studio_template') {
                continue;
            }

            $visibleProjects[] = $project;
        }

        $page = $pagination->page($visibleProjects);
        $res = new ListResource(meta: $page['meta']);
        foreach ($page['items'] as $project) {
            $res->pushData(new VisualStudioProjectResource($project));
        }

        return new JsonResponse($res);
    }

    private function filterByWorkFolder(
        VisualStudioProjectRepositoryInterface $projects,
        string $folderId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): VisualStudioProjectRepositoryInterface {
        if ($this->folders === null) {
            return $projects->filterById([]);
        }

        try {
            $folder = $this->folders->ofId($this->idOrFail($folderId, 'work_folder_id'));
        } catch (WorkFolderNotFoundException) {
            return $projects->filterById([]);
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            return $projects->filterById([]);
        }

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE && $this->accessScope !== null) {
            $allowed = $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $workspace);
            if (!array_filter($allowed, static fn (Id $id): bool => $id->equals($folder->getId()))) {
                return $projects->filterById([]);
            }
        }

        return $projects->filterByWorkFolder($folder);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use User\Domain\Entities\UserEntity;
use Watch\Application\Services\WatchFeatureGate;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/work-folders/[uuid:id]', method: RequestMethod::GET)]
class WorkFolderView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WatchFeatureGate $watch,
        #[Inject('option.features.visual_studio.is_enabled')]
        private bool $isVisualStudioEnabled = true,
        #[Inject('performance.work_folder_overview_enabled')]
        private bool $isOverviewEnabled = true,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        try {
            $folder = $this->folders->ofId(new Id($request->getAttribute('id')));
        } catch (WorkFolderNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (
            !$user->isAdmin()
            && !$folder->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'id');
        }

        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);

        return new ViewResponse('/templates/app/work-folder.twig', [
            'folder' => new WorkFolderResource($folder),
            'visual_studio_enabled' => $this->isVisualStudioAllowed($workspace),
            'work_folder_overview_enabled' => $this->isOverviewEnabled,
            'watch_enabled' => $this->watch->isEnabledFor($workspace),
        ]);
    }

    private function isVisualStudioAllowed(WorkspaceEntity $workspace): bool
    {
        if (!$this->isVisualStudioEnabled) {
            return false;
        }

        $sub = $workspace->getSubscription();

        if (!$sub) {
            return true;
        }

        return $sub->getPlan()->getConfig()->visualStudio->isEnabled;
    }
}

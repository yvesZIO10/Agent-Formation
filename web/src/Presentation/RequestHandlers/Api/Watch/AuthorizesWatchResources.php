<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

trait AuthorizesWatchResources
{
    use AuthorizesWorkFolderAccess;

    protected function findWatch(
        ServerRequestInterface $request,
        WatchRepositoryInterface $repository,
        Permission $permission,
        string $attribute = 'watch_id',
    ): WatchEntity {
        $watch = $repository->find(new Id((string) $request->getAttribute($attribute)));
        $this->assertWatchVisible($request, $watch, $permission, $attribute);
        return $watch;
    }

    protected function findRun(
        ServerRequestInterface $request,
        WatchRunRepositoryInterface $repository,
        Permission $permission,
    ): WatchRunEntity {
        $run = $repository->find(new Id((string) $request->getAttribute('run_id')));
        if ($run === null) {
            throw new NotFoundException(param: 'run_id');
        }
        $this->assertWatchVisible($request, $run->getWatch(), $permission, 'run_id');
        return $run;
    }

    protected function findSignal(
        ServerRequestInterface $request,
        WatchSignalRepositoryInterface $repository,
        Permission $permission,
    ): WatchSignalEntity {
        $signal = $repository->find(new Id((string) $request->getAttribute('signal_id')));
        if ($signal === null) {
            throw new NotFoundException(param: 'signal_id');
        }
        $this->assertWatchVisible($request, $signal->getWatch(), $permission, 'signal_id');
        return $signal;
    }

    protected function findAlert(
        ServerRequestInterface $request,
        WatchAlertRepositoryInterface $repository,
        Permission $permission,
    ): WatchAlertEntity {
        $alert = $repository->find(new Id((string) $request->getAttribute('alert_id')));
        if ($alert === null) {
            throw new NotFoundException(param: 'alert_id');
        }
        $this->assertWatchVisible($request, $alert->getWatch(), $permission, 'alert_id');
        return $alert;
    }

    private function assertWatchVisible(
        ServerRequestInterface $request,
        ?WatchEntity $watch,
        Permission $permission,
        string $param,
    ): void {
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (
            !$workspace instanceof WorkspaceEntity
            || $watch === null
            || !$watch->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: $param);
        }
        $this->denyUnlessWorkFolderGranted($permission, $request, $watch->getFolder());
    }
}

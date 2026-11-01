<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\StatusCode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\ProgressionAccessControl;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

trait AuthorizesProgressionAccess
{
    protected function denyUnlessCoachFeatureEnabled(bool $isEnabled): void
    {
        if (!$isEnabled) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    protected function denyUnlessProgressionGranted(
        Permission $permission,
        ServerRequestInterface $request,
        ?WorkspaceEntity $workspace = null
    ): void {
        /** @var UserEntity|null $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $workspace ??= $request->getAttribute(WorkspaceEntity::class);

        if (!$workspace instanceof WorkspaceEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        (new ProgressionAccessControl())->denyUnlessGranted($permission, $user, $workspace);
    }
}

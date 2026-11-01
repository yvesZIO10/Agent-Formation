<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\StatusCode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

trait AuthorizesWorkFolderAccess
{
    protected function denyUnlessWorkFolderGranted(
        Permission $permission,
        ServerRequestInterface $request,
        WorkspaceEntity|WorkFolderEntity|null $subject = null
    ): void {
        /** @var UserEntity|null $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $subject ??= $request->getAttribute(WorkspaceEntity::class);

        if (!$subject instanceof WorkspaceEntity && !$subject instanceof WorkFolderEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        // Unit tests and maintenance commands intentionally run without the
        // Doctrine bootstrappers. In shadow/legacy mode the shared ACL must
        // therefore remain optional; enforce mode still fails closed if the
        // configured decision service cannot be constructed.
        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            /** @var WorkFolderAccessControl $access */
            $access = \Application::make(WorkFolderAccessControl::class);
        } else {
            $access = new WorkFolderAccessControl();
        }
        $access->denyUnlessGranted($permission, $user, $subject);
    }
}

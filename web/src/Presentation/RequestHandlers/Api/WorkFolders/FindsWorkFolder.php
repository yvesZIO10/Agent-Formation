<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

trait FindsWorkFolder
{
    protected function findWorkFolder(
        ServerRequestInterface $request,
        WorkFolderRepositoryInterface $folders,
        ?string $attribute = 'id',
        Permission $permission = Permission::WORK_FOLDER_READ
    ): WorkFolderEntity {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $id = (string) $request->getAttribute($attribute);

        try {
            $folder = $folders->ofId(new Id($id));
        } catch (WorkFolderNotFoundException $th) {
            throw new NotFoundException(param: $attribute ?? 'id', previous: $th);
        }

        $user = $request->getAttribute(UserEntity::class);
        if (
            (!$user instanceof UserEntity || $user->getRole() !== Role::ADMIN)
            && !$folder->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: $attribute ?? 'id');
        }

        $this->denyUnlessWorkFolderGranted($permission, $request, $folder);

        return $folder;
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Exceptions\CoachSessionNotFoundException;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

trait FindsCoachSession
{
    protected function findCoachSession(
        ServerRequestInterface $request,
        CoachSessionRepositoryInterface $sessions,
        string $attribute = 'id',
        Permission $permission = Permission::PROGRESSION_READ
    ): CoachSessionEntity {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute($attribute);

        try {
            $session = $sessions->ofId(new Id($id));
        } catch (CoachSessionNotFoundException $th) {
            throw new NotFoundException(param: $attribute, previous: $th);
        }

        if (!$session->getWorkspace()->getId()->equals($workspace->getId())
            || !$session->getUser()->getId()->equals($user->getId())
        ) {
            throw new NotFoundException(param: $attribute);
        }

        $this->denyUnlessProgressionGranted($permission, $request, $workspace);

        return $session;
    }
}

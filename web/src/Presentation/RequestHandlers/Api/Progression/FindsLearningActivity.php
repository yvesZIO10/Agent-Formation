<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Exceptions\LearningActivityNotFoundException;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

trait FindsLearningActivity
{
    protected function findLearningActivity(
        ServerRequestInterface $request,
        LearningActivityRepositoryInterface $activities,
        string $attribute = 'activity_id',
        Permission $permission = Permission::PROGRESSION_READ
    ): LearningActivityEntity {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute($attribute);

        try {
            $activity = $activities->ofId(new Id($id));
        } catch (LearningActivityNotFoundException $th) {
            throw new NotFoundException(param: $attribute, previous: $th);
        }

        if (!$activity->getWorkspace()->getId()->equals($workspace->getId())
            || !$activity->getUser()->getId()->equals($user->getId())
        ) {
            throw new NotFoundException(param: $attribute);
        }

        $this->denyUnlessProgressionGranted($permission, $request, $workspace);

        return $activity;
    }
}

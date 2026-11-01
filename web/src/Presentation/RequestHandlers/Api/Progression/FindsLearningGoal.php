<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningGoalNotFoundException;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

trait FindsLearningGoal
{
    protected function findLearningGoal(
        ServerRequestInterface $request,
        LearningGoalRepositoryInterface $goals,
        string $attribute = 'id',
        Permission $permission = Permission::PROGRESSION_READ
    ): LearningGoalEntity {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute($attribute);

        try {
            $goal = $goals->ofId(new Id($id));
        } catch (LearningGoalNotFoundException $th) {
            throw new NotFoundException(param: $attribute, previous: $th);
        }

        if (!$goal->getWorkspace()->getId()->equals($workspace->getId())
            || !$goal->getUser()->getId()->equals($user->getId())
        ) {
            throw new NotFoundException(param: $attribute);
        }

        $this->denyUnlessProgressionGranted($permission, $request, $workspace);

        return $goal;
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\Exceptions\LearningMemoryCardNotFoundException;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

trait FindsLearningMemoryCard
{
    protected function findLearningMemoryCard(
        ServerRequestInterface $request,
        LearningMemoryCardRepositoryInterface $memoryCards,
        string $attribute = 'card_id',
        Permission $permission = Permission::PROGRESSION_READ
    ): LearningMemoryCardEntity {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute($attribute);

        try {
            $card = $memoryCards->ofId(new Id($id));
        } catch (LearningMemoryCardNotFoundException $th) {
            throw new NotFoundException(param: $attribute, previous: $th);
        }

        if (!$card->getWorkspace()->getId()->equals($workspace->getId())
            || !$card->getUser()->getId()->equals($user->getId())
        ) {
            throw new NotFoundException(param: $attribute);
        }

        $this->denyUnlessProgressionGranted($permission, $request, $workspace);

        return $card;
    }
}

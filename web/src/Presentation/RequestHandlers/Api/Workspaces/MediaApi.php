<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Catalogue;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * A video of the company, for the people who ask for tutorials: creators,
 * owners and admins (lot 4). A learner reads it only through a lesson of a
 * course they may follow, when the handler hands the catalogue (lot 6,
 * palier 2). Anyone else, or another company, gets a 404, the same as for a
 * video that does not exist.
 */
abstract class MediaApi extends WorkspaceApi
{
    protected function asset(
        WorkspaceAccessControl $ac,
        EntityManagerInterface $em,
        ServerRequestInterface $request,
        bool $ready = true,
        ?Catalogue $catalogue = null,
    ): MediaAssetEntity {
        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity) {
            throw new NotFoundException(param: 'mid');
        }
        $workspace = $catalogue === null
            ? $ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'))
            : $ac->getLearningWorkspace($user, $request->getAttribute('id'));
        // A buyer of the market place, with no role in the company, reads as a learner (lot 6, palier 6, PR 3).
        $learner = in_array($ac->roleOf($user, $workspace), [null, WorkspaceMembershipRole::LEARNER], true);
        $asset = $em->find(MediaAssetEntity::class, new Id($request->getAttribute('mid')));
        if (
            !$asset instanceof MediaAssetEntity
            || !$asset->getWorkspace()->getId()->equals($workspace->getId())
            || (($ready || $learner) && $asset->getStatus() !== MediaAssetEntity::READY)
            || ($learner && ($asset->isCandidate() || $catalogue?->shows($asset, $user) !== true))
        ) {
            throw new NotFoundException(param: 'mid');
        }

        return $asset;
    }

    protected function base(ServerRequestInterface $request): string
    {
        return "/api/workspaces/{$request->getAttribute('id')}/media/{$request->getAttribute('mid')}";
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * A video of the company, for the people who ask for tutorials: creators,
 * owners and admins (lot 4). Anyone else, a learner or another company, gets
 * a 404, the same as for a video that does not exist.
 */
abstract class MediaApi extends WorkspaceApi
{
    protected function asset(WorkspaceAccessControl $ac, EntityManagerInterface $em, ServerRequestInterface $request, bool $ready = true): MediaAssetEntity
    {
        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity) {
            throw new NotFoundException(param: 'mid');
        }
        $workspace = $ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $asset = $em->find(MediaAssetEntity::class, new Id($request->getAttribute('mid')));
        if (
            !$asset instanceof MediaAssetEntity
            || !$asset->getWorkspace()->getId()->equals($workspace->getId())
            || ($ready && $asset->getStatus() !== MediaAssetEntity::READY)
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

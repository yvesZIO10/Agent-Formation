<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Learning\Application\LearningPaths;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The published paths of the company (lot 6, palier 4), for every member:
 * the list and one path, with where this person is in each of its courses.
 * A draft or a path of another company is a 404.
 */
#[Route(path: '/[uuid:id]/catalogue/paths', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/paths/[uuid:pid]', method: RequestMethod::GET)]
class CataloguePathsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private LearningPaths $paths,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));

        if ($request->getAttribute('pid') === null) {
            return new JsonResponse(['object' => 'list', 'data' => $this->paths->published($user)], headers: ['Cache-Control' => 'no-store']);
        }
        $path = $this->paths->followable($request->getAttribute('pid'), $workspace) ?? throw new NotFoundException(param: 'pid');

        return new JsonResponse(['data' => $this->paths->follow($path, $user)], headers: ['Cache-Control' => 'no-store']);
    }
}

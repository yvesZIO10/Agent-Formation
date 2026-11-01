<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\Publishing\VisualStudioProjectPublisher;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/share', method: RequestMethod::DELETE)]
class DeleteVisualStudioProjectShareRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private VisualStudioProjectRepositoryInterface $projects,
        private VisualStudioProjectPublisher $publisher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $project = $this->findProject(
            $this->projects,
            (string) $request->getAttribute('id'),
            $workspace,
            $user,
            AccessCapability::PUBLISH,
        );

        // Un lien révoqué ne revient jamais : le publisher retire le jeton et pose revoked_at.
        if (!empty(($project->getMetadata() ?? [])['read_only_share'])) {
            $this->publisher->unpublish($project);
            $this->projects->flush();
        }

        return new JsonResponse(new VisualStudioProjectResource($project));
    }
}

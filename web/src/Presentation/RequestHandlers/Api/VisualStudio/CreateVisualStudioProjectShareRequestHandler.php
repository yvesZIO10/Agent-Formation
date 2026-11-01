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

#[Route(path: '/[uuid:id]/share', method: RequestMethod::POST)]
class CreateVisualStudioProjectShareRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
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

        $this->publisher->publish($project);
        $this->projects->flush();

        return new JsonResponse(new VisualStudioProjectResource($project));
    }
}

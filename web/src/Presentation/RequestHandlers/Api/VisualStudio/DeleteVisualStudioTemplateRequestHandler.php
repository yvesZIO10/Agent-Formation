<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Access\Application\Services\ResourceTrashService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\VisualStudioTemplateResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/templates/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteVisualStudioTemplateRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private VisualStudioProjectRepositoryInterface $projects,
        private ?ResourceTrashService $trash = null,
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
            AccessCapability::TRASH,
        );
        $metadata = $project->getMetadata() ?? [];

        if (($metadata['document_type'] ?? null) !== 'visual_studio_template') {
            throw new NotFoundException();
        }

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            ($this->trash ?? throw new \LogicException('Resource trash service is unavailable.'))
                ->trash($user, $project);
        } else {
            $project->setStatus(VisualStudioProjectEntity::STATUS_ARCHIVED);
            $this->projects->flush();
        }

        return new JsonResponse(new VisualStudioTemplateResource($project, $user));
    }
}

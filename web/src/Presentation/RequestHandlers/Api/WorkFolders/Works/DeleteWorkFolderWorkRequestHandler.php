<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Works;

use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Exceptions\WorkFolderWorkNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderWorkRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class DeleteWorkFolderWorkRequestHandler extends WorkFolderWorkObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderWorkRepositoryInterface $works
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $work = $this->works->ofId(new Id((string) $request->getAttribute('id')));
        } catch (WorkFolderWorkNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (!$work->getFolder()->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'id');
        }

        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $workspace);

        $this->works->remove($work)->flush();

        return new JsonResponse(['deleted' => true]);
    }
}

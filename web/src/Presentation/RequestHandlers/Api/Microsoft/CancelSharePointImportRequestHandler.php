<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/imports/[uuid:import_id]/cancel', method: RequestMethod::POST)]
final class CancelSharePointImportRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private SharePointImportJobRepositoryInterface $jobs,
        private WorkFolderAccessControl $access,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private SharePointImportService $imports,
    ) {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, (string) $request->getAttribute('workspace_id'));
        $job = $this->jobs->findForWorkspaceAndId(
            new Id((string) $request->getAttribute('workspace_id')),
            new Id((string) $request->getAttribute('import_id')),
        );
        if ($job === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $job->getBinding()->getWorkFolder());
        $this->imports->cancel($actor, $job);
        return new JsonResponse(['state' => $job->getState()->value], headers: ['Cache-Control' => 'no-store']);
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Write\SharePointWriteService;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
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

#[Route(path: '/writes/[uuid:write_id]/cancel', method: RequestMethod::POST)]
final class CancelSharePointWriteOperationRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private SharePointWriteOperationRepositoryInterface $operations, private WorkFolderAccessControl $access, private WorkspaceKnowledgeAccessControl $knowledge, private SharePointWriteService $writes)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */ $actor = $request->getAttribute(UserEntity::class);
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, (string) $request->getAttribute('workspace_id'));
        $operation = $this->operations->findForWorkspaceAndId(new Id((string) $request->getAttribute('workspace_id')), new Id((string) $request->getAttribute('write_id')));
        if ($operation === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $operation->getBinding()->getWorkFolder());
        $this->writes->cancel($actor, $operation);
        return new JsonResponse(['state' => $operation->getState()->value], headers: ['Cache-Control' => 'no-store']);
    }
}

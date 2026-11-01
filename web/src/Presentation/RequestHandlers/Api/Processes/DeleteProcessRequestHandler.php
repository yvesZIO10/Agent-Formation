<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Removes a process; the runs already launched go on with their copy. */
#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
final class DeleteProcessRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private WorkspaceAccessControl $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (!$this->access->canManageWorkspace($request->getAttribute(UserEntity::class), $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $this->templates->delete((string) $request->getAttribute('id'), (string) $workspace->getId());

        return new EmptyResponse();
    }
}

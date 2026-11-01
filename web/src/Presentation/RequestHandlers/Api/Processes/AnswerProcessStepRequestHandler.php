<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A run's step answered (trou n°13): « approve » or « refuse » with its reason on an approval,
 * or « cancel » for the whole run, by whoever launched it or a manager.
 */
#[Route(path: '/runs/[uuid:id]/[approve|refuse|cancel:action]', method: RequestMethod::POST)]
final class AnswerProcessStepRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessRuns $runs,
        private WorkFolderRepositoryInterface $folders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $run = $this->runs->get((string) $request->getAttribute('id'), (string) $workspace->getId());
        $folder = $this->folders->ofId(new Id($run['payload']['folder_id']));
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);
        $body = (array) $request->getParsedBody();
        $action = (string) $request->getAttribute('action');
        if ($action === 'cancel') {
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);

            return new JsonResponse($this->runs->view($this->runs->cancel($run)));
        }
        $nodeId = (string) ($body['node'] ?? '');
        $run = $this->runs->decide($run, $nodeId, $user, $action === 'approve', (string) ($body['reason'] ?? ''));

        return new JsonResponse($this->runs->view($run));
    }
}

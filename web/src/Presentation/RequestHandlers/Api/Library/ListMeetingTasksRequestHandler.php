<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Services\MeetingReportService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The tasks created from a meeting (lot 3, 30/10), and who sees the meeting:
 * a task given to anyone else keeps its text, its link stays closed to them.
 * A task in a folder the reader cannot see says only that it exists.
 */
#[Route(path: '/library/transcriptions/[uuid:id]/tasks', method: RequestMethod::GET)]
class ListMeetingTasksRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private MeetingReportService $reports,
        private WorkFolderTaskRepositoryInterface $tasks,
        private WorkFolderAccessControl $folders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $meeting = $this->reports->meeting((string) $request->getAttribute('id'), $workspace);
        if ($meeting === null) {
            throw new NotFoundException(param: 'id');
        }
        $this->accessControl->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $meeting);

        $found = [];
        $tasks = $this->tasks->filterByWorkspace($workspace)->filterByMeeting((string) $meeting->getId());
        foreach ($tasks as $task) {
            $readable = $this->folders->isGranted(Permission::WORK_FOLDER_READ, $user, $task->getFolder());
            $found[] = [
                'action' => $task->getMetadata()['meeting_action'] ?? null,
                'readable' => $readable,
                'id' => $readable ? (string) $task->getId() : null,
                'title' => $readable ? $task->getTitle() : null,
                'status' => $readable ? $task->getStatus()->value : null,
                'document_id' => $readable ? (string) $task->getDocument()->getId() : null,
            ];
        }

        $seeing = [];
        foreach ([$workspace->getOwner(), ...$workspace->getUsers()] as $member) {
            if ($this->accessControl->isGranted(Permission::LIBRARY_ITEM_READ, $member, $meeting)) {
                $seeing[] = (string) $member->getId();
            }
        }

        return new JsonResponse(['object' => 'list', 'data' => $found, 'seeing' => $seeing]);
    }
}

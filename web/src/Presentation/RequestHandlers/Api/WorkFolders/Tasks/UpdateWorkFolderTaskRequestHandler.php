<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Title;
use DateTime;
use DateTimeInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Services\TaskNotices;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkFolderTaskRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderTaskRepositoryInterface $tasks,
        private ?TaskAssignee $assignees = null,
        private ?TaskNotices $notices = null,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
        private ?\Presentation\Services\ProcessRuns $processes = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|nullable|string',
            'status' => 'sometimes|string|in:todo,in_progress,waiting,done,cancelled',
            'priority' => 'sometimes|string|in:low,normal,high,urgent',
            'due_at' => 'sometimes|nullable|string',
            'remind_at' => 'sometimes|nullable|string',
            'assignee_id' => 'sometimes|nullable|uuid',
            'sort_order' => 'sometimes|integer',
            'metadata' => 'sometimes|array',
        ]);

        $task = $this->findTaskToUpdate($request, $this->tasks);
        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'title') && $payload->title) {
            /** @var UserEntity $user */
            $user = $request->getAttribute(UserEntity::class);
            if (
                !(new LibraryItemReadPolicy())->isGranted(
                    $user,
                    $task->getDocument(),
                    $task->getFolder()->getWorkspace()
                )
            ) {
                throw new NotFoundException(param: 'id');
            }

            $task->setTitle($payload->title);
            $task->getDocument()->setTitle(new Title($payload->title));
        }

        if (property_exists($payload, 'description')) {
            $task->setDescription($payload->description ?: null);
        }

        $wasDone = $task->getStatus() === WorkFolderTaskStatus::DONE;
        if (property_exists($payload, 'status') && $payload->status) {
            $task->setStatus(WorkFolderTaskStatus::from($payload->status));
        }

        if (property_exists($payload, 'priority') && $payload->priority) {
            $task->setPriority(WorkFolderTaskPriority::from($payload->priority));
        }

        if (property_exists($payload, 'due_at')) {
            $task->setDueAt($this->date($payload->due_at, 'due_at'));
        }

        if (property_exists($payload, 'remind_at')) {
            $task->setRemindAt($this->date($payload->remind_at, 'remind_at'));
        }

        $before = (string) $task->getAssignee()?->getId();
        if ($this->assignees !== null && property_exists($payload, 'assignee_id')) {
            $task->setAssignee($this->assignees->resolve($payload->assignee_id, $task->getFolder()));
        }

        if (property_exists($payload, 'sort_order')) {
            $task->setSortOrder((int) $payload->sort_order);
        }

        if (property_exists($payload, 'metadata')) {
            $task->setMetadata($payload->metadata);
        }

        $this->tasks->flush();

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        // A task just done starts the folder's routines that listen to it (trou n°12).
        if (!$wasDone && $task->getStatus() === WorkFolderTaskStatus::DONE) {
            $this->missionEvents?->taskCompleted($task);
        }
        if ((string) $task->getAssignee()?->getId() !== $before) {
            $this->notices?->assigned($task, $user);
        }
        // A process step's task done: its process moves on now, not at the next minute (trou n°13).
        $this->processes?->taskChanged($task);

        return new JsonResponse(new WorkFolderTaskResource($task, $user));
    }

    private function date(mixed $value, string $field): ?DateTimeInterface
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return new DateTime('@' . (string) (int) $value);
            }

            return new DateTime((string) $value);
        } catch (Throwable $th) {
            throw new ValidationException('Invalid date.', $field, previous: $th);
        }
    }
}

<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Works;

use DateTime;
use DateTimeInterface;
use Throwable;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkFolderWorkResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderWorkEntity;
use WorkFolder\Domain\Exceptions\WorkFolderItemNotFoundException;
use WorkFolder\Domain\Exceptions\WorkFolderWorkNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderWorkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkState;
use Workspace\Domain\Entities\WorkspaceEntity;

class UpdateWorkFolderWorkRequestHandler extends WorkFolderWorkObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderWorkRepositoryInterface $works,
        private WorkFolderItemRepositoryInterface $items
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'string',
            'description' => 'string',
            'state' => 'string|in:todo,in_progress,waiting,done,cancelled',
            'priority' => 'string|in:low,normal,high,urgent',
            'due_at' => 'string',
            'starts_at' => 'string',
            'ends_at' => 'string',
            'artifact_item_id' => 'sometimes|nullable|uuid',
        ]);

        $work = $this->findWork($request);
        $payload = (object) $request->getParsedBody();
        $startsAt = property_exists($payload, 'starts_at')
            ? $this->date($payload->starts_at, 'starts_at')
            : $work->getStartsAt();
        $dueAt = property_exists($payload, 'due_at')
            ? $this->date($payload->due_at, 'due_at')
            : $work->getDueAt();
        $endsAt = property_exists($payload, 'ends_at')
            ? $this->date($payload->ends_at, 'ends_at')
            : $work->getEndsAt();

        $this->validateTimeline($startsAt, $dueAt, $endsAt);

        if (property_exists($payload, 'title') && $payload->title) {
            $work->setTitle($payload->title);
        }

        if (property_exists($payload, 'description')) {
            $work->setDescription($payload->description ?: null);
        }

        if (property_exists($payload, 'state') && $payload->state) {
            $work->setState(WorkFolderWorkState::from($payload->state));
        }

        if (property_exists($payload, 'priority') && $payload->priority) {
            $work->setPriority(WorkFolderWorkPriority::from($payload->priority));
        }

        if (property_exists($payload, 'due_at')) {
            $work->setDueAt($dueAt);
        }

        if (property_exists($payload, 'starts_at')) {
            $work->setStartsAt($startsAt);
        }

        if (property_exists($payload, 'ends_at')) {
            $work->setEndsAt($endsAt);
        }

        if (property_exists($payload, 'artifact_item_id')) {
            $work->setArtifactItem($this->artifactFromPayload($payload, $work->getFolder()));
        }

        $this->works->flush();

        return new JsonResponse(new WorkFolderWorkResource($work));
    }

    private function findWork(ServerRequestInterface $request): WorkFolderWorkEntity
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

        return $work;
    }

    private function artifactFromPayload(object $payload, WorkFolderEntity $folder): ?WorkFolderItemEntity
    {
        if (!$payload->artifact_item_id) {
            return null;
        }

        try {
            $item = $this->items->ofId(new Id($payload->artifact_item_id));
        } catch (WorkFolderItemNotFoundException $th) {
            throw new NotFoundException(param: 'artifact_item_id', previous: $th);
        }

        if (
            !$item->getFolder()->getId()->equals($folder->getId())
            || $item->getType() !== WorkFolderItemType::ARTIFACT
        ) {
            throw new ValidationException('AI output must belong to this work folder.', 'artifact_item_id');
        }

        return $item;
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

    private function validateTimeline(
        ?DateTimeInterface $startsAt,
        ?DateTimeInterface $dueAt,
        ?DateTimeInterface $endsAt
    ): void {
        if ($startsAt && $dueAt && $startsAt->getTimestamp() > $dueAt->getTimestamp()) {
            throw new ValidationException('Due date must be on or after the start date.', 'due_at');
        }

        if ($startsAt && $endsAt && $startsAt->getTimestamp() > $endsAt->getTimestamp()) {
            throw new ValidationException('End date must be on or after the start date.', 'ends_at');
        }

        if ($dueAt && $endsAt && $dueAt->getTimestamp() > $endsAt->getTimestamp()) {
            throw new ValidationException('End date must be on or after the due date.', 'ends_at');
        }
    }
}

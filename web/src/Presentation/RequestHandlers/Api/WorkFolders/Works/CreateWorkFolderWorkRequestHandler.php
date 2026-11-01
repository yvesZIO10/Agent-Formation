<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Works;

use DateTime;
use DateTimeInterface;
use Throwable;
use Easy\Http\Message\StatusCode;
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
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderWorkEntity;
use WorkFolder\Domain\Exceptions\WorkFolderItemNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderWorkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkState;

class CreateWorkFolderWorkRequestHandler extends WorkFolderWorksApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderWorkRepositoryInterface $works,
        private WorkFolderItemRepositoryInterface $items
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'required|string',
            'description' => 'string',
            'state' => 'string|in:todo,in_progress,waiting,done,cancelled',
            'priority' => 'string|in:low,normal,high,urgent',
            'due_at' => 'string',
            'starts_at' => 'string',
            'ends_at' => 'string',
            'artifact_item_id' => 'sometimes|nullable|uuid',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();
        $startsAt = $this->date(property_exists($payload, 'starts_at') ? $payload->starts_at : null, 'starts_at');
        $dueAt = $this->date(property_exists($payload, 'due_at') ? $payload->due_at : null, 'due_at');
        $endsAt = $this->date(property_exists($payload, 'ends_at') ? $payload->ends_at : null, 'ends_at');

        $this->validateTimeline($startsAt, $dueAt, $endsAt);

        $work = new WorkFolderWorkEntity($folder, $payload->title, $user);
        $work
            ->setDescription(property_exists($payload, 'description') ? ($payload->description ?: null) : null)
            ->setState(property_exists($payload, 'state') && $payload->state ? WorkFolderWorkState::from($payload->state) : WorkFolderWorkState::TODO)
            ->setPriority(property_exists($payload, 'priority') && $payload->priority ? WorkFolderWorkPriority::from($payload->priority) : WorkFolderWorkPriority::NORMAL)
            ->setDueAt($dueAt)
            ->setStartsAt($startsAt)
            ->setEndsAt($endsAt)
            ->setArtifactItem($this->artifactFromPayload($payload, $folder));

        $this->works->add($work)->flush();

        return new JsonResponse(new WorkFolderWorkResource($work), StatusCode::CREATED);
    }

    private function artifactFromPayload(object $payload, WorkFolderEntity $folder): ?WorkFolderItemEntity
    {
        if (!property_exists($payload, 'artifact_item_id') || !$payload->artifact_item_id) {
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

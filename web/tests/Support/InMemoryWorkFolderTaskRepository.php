<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use DateTimeInterface;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryWorkFolderTaskRepository implements WorkFolderTaskRepositoryInterface
{
    /** @var array<string,WorkFolderTaskEntity> */
    private array $tasks = [];

    /** @var array<int,callable(WorkFolderTaskEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;
    private ?string $sort = null;

    public function add(WorkFolderTaskEntity $task): static
    {
        $this->tasks[$this->key($task->getId())] = $task;

        return $this;
    }

    public function remove(WorkFolderTaskEntity $task): static
    {
        unset($this->tasks[$this->key($task->getId())]);

        return $this;
    }

    public function ofId(Id $id): WorkFolderTaskEntity
    {
        $key = $this->key($id);
        if (!isset($this->tasks[$key])) {
            throw new WorkFolderTaskNotFoundException($id);
        }

        return $this->tasks[$key];
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->withFilter(
            fn(WorkFolderTaskEntity $task): bool => $task->getFolder()->getId()->equals($folder->getId())
        );
    }

    public function filterByFolders(array $folders): static
    {
        $folderIds = array_map(
            static fn(WorkFolderEntity $folder): string => (string) $folder->getId()->getValue(),
            $folders
        );

        return $this->withFilter(
            static fn(WorkFolderTaskEntity $task): bool => in_array(
                (string) $task->getFolder()->getId()->getValue(),
                $folderIds,
                true
            )
        );
    }

    public function withOverviewRelations(): static
    {
        return clone $this;
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->withFilter(
            fn(WorkFolderTaskEntity $task): bool => $task->getFolder()
                ->getWorkspace()
                ->getId()
                ->equals($workspace->getId())
        );
    }

    public function filterByStatus(WorkFolderTaskStatus $status): static
    {
        return $this->withFilter(fn(WorkFolderTaskEntity $task): bool => $task->getStatus() === $status);
    }

    public function filterByMeeting(string $meetingId): static
    {
        return $this->withFilter(
            fn(WorkFolderTaskEntity $task): bool => ($task->getMetadata()['meeting_id'] ?? null) === $meetingId
        );
    }

    public function filterByAssignee(Id $userId): static
    {
        return $this->withFilter(
            fn(WorkFolderTaskEntity $task): bool => $task->getAssignee()?->getId()->equals($userId) === true
        );
    }

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->withFilter(
            static function (WorkFolderTaskEntity $task) use ($start, $end): bool {
                if ($start && $task->getCreatedAt() < $start) {
                    return false;
                }

                if ($end && $task->getCreatedAt() > $end) {
                    return false;
                }

                return true;
            }
        );
    }

    public function sortByCreated(SortDirection $dir): static
    {
        $clone = clone $this;
        $clone->sort = $dir === SortDirection::DESC ? 'created_desc' : 'created_asc';

        return $clone;
    }

    public function open(): static
    {
        return $this->withFilter(
            fn(WorkFolderTaskEntity $task): bool => !in_array(
                $task->getStatus(),
                [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED],
                true
            )
        );
    }

    public function dueFirst(): static
    {
        $clone = clone $this;
        $clone->sort = 'due_first';

        return $clone;
    }

    public function manualOrder(): static
    {
        $clone = clone $this;
        $clone->sort = 'manual_order';

        return $clone;
    }

    public function getIterator(): Iterator
    {
        $tasks = array_values(array_filter(
            $this->tasks,
            fn(WorkFolderTaskEntity $task): bool => $this->passes($task)
        ));

        usort($tasks, function (WorkFolderTaskEntity $a, WorkFolderTaskEntity $b): int {
            return match ($this->sort) {
                'due_first' => ($a->getDueAt()?->getTimestamp() ?? PHP_INT_MAX)
                    <=> ($b->getDueAt()?->getTimestamp() ?? PHP_INT_MAX),
                'manual_order' => [$a->getSortOrder(), $a->getCreatedAt()]
                    <=> [$b->getSortOrder(), $b->getCreatedAt()],
                'created_desc' => $b->getCreatedAt() <=> $a->getCreatedAt(),
                'created_asc' => $a->getCreatedAt() <=> $b->getCreatedAt(),
                default => 0,
            };
        });

        if ($this->limit !== null) {
            $tasks = array_slice($tasks, 0, $this->limit);
        }

        return new ArrayIterator($tasks);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->tasks = array_slice($this->tasks, $start, $size, true);

        return $clone;
    }

    public function count(): int
    {
        return iterator_count($this->getIterator());
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        $clone = clone $this;
        $clone->limit = $maxResults->value;

        return $clone;
    }

    private function withFilter(callable $filter): static
    {
        $clone = clone $this;
        $clone->filters[] = $filter;

        return $clone;
    }

    private function passes(WorkFolderTaskEntity $task): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($task)) {
                return false;
            }
        }

        return true;
    }

    private function key(Id $id): string
    {
        return (string) $id->getValue();
    }
}

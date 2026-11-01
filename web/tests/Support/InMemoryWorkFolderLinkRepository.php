<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderLinkNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

final class InMemoryWorkFolderLinkRepository implements WorkFolderLinkRepositoryInterface
{
    /** @var array<string,WorkFolderLinkEntity> */
    private array $links = [];

    /** @var array<int,callable(WorkFolderLinkEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    public function add(WorkFolderLinkEntity $link): static
    {
        $this->links[$this->key($link->getId())] = $link;

        return $this;
    }

    public function remove(WorkFolderLinkEntity $link): static
    {
        unset($this->links[$this->key($link->getId())]);

        return $this;
    }

    public function ofId(Id $id): WorkFolderLinkEntity
    {
        $key = $this->key($id);
        if (!isset($this->links[$key])) {
            throw new WorkFolderLinkNotFoundException($id);
        }

        return $this->links[$key];
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->withFilter(
            fn(WorkFolderLinkEntity $link): bool => $link->getFolder()->getId()->equals($folder->getId())
        );
    }

    public function filterFolderLevel(): static
    {
        return $this->withFilter(fn(WorkFolderLinkEntity $link): bool => $link->getTask() === null);
    }

    public function filterTaskLevel(): static
    {
        return $this->withFilter(fn(WorkFolderLinkEntity $link): bool => $link->getTask() !== null);
    }

    public function filterByTask(WorkFolderTaskEntity $task): static
    {
        return $this->withFilter(
            fn(WorkFolderLinkEntity $link): bool => $link->getTask()?->getId()->equals($task->getId()) ?? false
        );
    }

    public function filterByTasks(array $tasks): static
    {
        $taskIds = array_map(
            static fn(WorkFolderTaskEntity $task): string => (string) $task->getId()->getValue(),
            $tasks
        );

        return $this->withFilter(
            static fn(WorkFolderLinkEntity $link): bool => $link->getTask() !== null
                && in_array((string) $link->getTask()->getId()->getValue(), $taskIds, true)
        );
    }

    public function withOverviewRelations(): static
    {
        return clone $this;
    }

    public function filterByType(WorkFolderLinkType $type): static
    {
        return $this->withFilter(fn(WorkFolderLinkEntity $link): bool => $link->getType() === $type);
    }

    public function filterByResource(WorkFolderLinkType $type, Id $resourceId): static
    {
        return $this->withFilter(
            fn(WorkFolderLinkEntity $link): bool => $link->getType() === $type
                && $link->getResourceId()->equals($resourceId)
        );
    }

    public function recentFirst(): Iterator
    {
        $links = iterator_to_array($this->getIterator(), false);
        usort(
            $links,
            fn(WorkFolderLinkEntity $a, WorkFolderLinkEntity $b): int => $b->getCreatedAt() <=> $a->getCreatedAt()
        );

        return new ArrayIterator($links);
    }

    public function getIterator(): Iterator
    {
        $links = array_values(array_filter(
            $this->links,
            fn(WorkFolderLinkEntity $link): bool => $this->passes($link)
        ));

        if ($this->limit !== null) {
            $links = array_slice($links, 0, $this->limit);
        }

        return new ArrayIterator($links);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->links = array_slice($this->links, $start, $size, true);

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

    private function passes(WorkFolderLinkEntity $link): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($link)) {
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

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
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Exceptions\WorkFolderItemNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryWorkFolderItemRepository implements WorkFolderItemRepositoryInterface
{
    /** @var array<string,WorkFolderItemEntity> */
    private array $items = [];

    /** @var array<int,callable(WorkFolderItemEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;
    private ?string $sort = null;

    public function add(WorkFolderItemEntity $item): static
    {
        $this->items[$this->key($item->getId())] = $item;

        return $this;
    }

    public function remove(WorkFolderItemEntity $item): static
    {
        unset($this->items[$this->key($item->getId())]);

        return $this;
    }

    public function ofId(Id $id): WorkFolderItemEntity
    {
        $key = $this->key($id);
        if (!isset($this->items[$key])) {
            throw new WorkFolderItemNotFoundException($id);
        }

        return $this->items[$key];
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->withFilter(
            fn(WorkFolderItemEntity $item): bool => $item->getFolder()->getId()->equals($folder->getId())
        );
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->withFilter(
            fn(WorkFolderItemEntity $item): bool => $item->getFolder()->getWorkspace()->getId()->equals($workspace->getId())
        );
    }

    public function filterByType(WorkFolderItemType $type): static
    {
        return $this->withFilter(fn(WorkFolderItemEntity $item): bool => $item->getType() === $type);
    }

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->withFilter(
            static function (WorkFolderItemEntity $item) use ($start, $end): bool {
                if ($start && $item->getCreatedAt() < $start) {
                    return false;
                }

                if ($end && $item->getCreatedAt() > $end) {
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

    public function recentFirst(): Iterator
    {
        return $this->sortByCreated(SortDirection::DESC)->getIterator();
    }

    public function getIterator(): Iterator
    {
        $items = array_values(array_filter(
            $this->items,
            fn(WorkFolderItemEntity $item): bool => $this->passes($item)
        ));

        usort($items, function (WorkFolderItemEntity $a, WorkFolderItemEntity $b): int {
            return match ($this->sort) {
                'created_desc' => $b->getCreatedAt() <=> $a->getCreatedAt(),
                'created_asc' => $a->getCreatedAt() <=> $b->getCreatedAt(),
                default => 0,
            };
        });

        if ($this->limit !== null) {
            $items = array_slice($items, 0, $this->limit);
        }

        return new ArrayIterator($items);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->items = array_slice($this->items, $start, $size, true);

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

    private function passes(WorkFolderItemEntity $item): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($item)) {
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

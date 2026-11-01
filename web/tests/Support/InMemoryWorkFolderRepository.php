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
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryWorkFolderRepository implements WorkFolderRepositoryInterface
{
    /** @var array<string,WorkFolderEntity> */
    private array $folders = [];

    /** @var array<int,callable(WorkFolderEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;
    private ?string $sort = null;

    public function add(WorkFolderEntity $folder): static
    {
        $this->folders[$this->key($folder->getId())] = $folder;
        return $this;
    }

    public function remove(WorkFolderEntity $folder): static
    {
        unset($this->folders[$this->key($folder->getId())]);
        return $this;
    }

    public function ofId(Id $id): WorkFolderEntity
    {
        $key = $this->key($id);
        if (!isset($this->folders[$key])) {
            throw new WorkFolderNotFoundException($id);
        }

        return $this->folders[$key];
    }

    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        $id = $workspace instanceof WorkspaceEntity ? $workspace->getId() : $workspace;
        return $this->withFilter(fn(WorkFolderEntity $folder): bool => $folder->getWorkspace()->getId()->equals($id));
    }

    public function filterById(Id|array $ids): static
    {
        $ids = $ids instanceof Id ? [$ids] : $ids;
        return $this->withFilter(static function (WorkFolderEntity $folder) use ($ids): bool {
            foreach ($ids as $id) {
                if ($folder->getId()->equals($id)) {
                    return true;
                }
            }
            return false;
        });
    }

    public function excludeOwnedBy(\User\Domain\Entities\UserEntity $user): static
    {
        return $this->withFilter(
            fn(WorkFolderEntity $folder): bool => !$folder->getOwner()?->getId()->equals($user->getId())
        );
    }

    public function filterByParent(WorkFolderEntity $parent): static
    {
        return $this->withFilter(
            fn(WorkFolderEntity $folder): bool => $folder->getParent()?->getId()->equals($parent->getId()) ?? false
        );
    }

    public function filterRoot(): static
    {
        return $this->withFilter(fn(WorkFolderEntity $folder): bool => $folder->getParent() === null);
    }

    public function filterNotTrashed(): static
    {
        return $this->withFilter(fn(WorkFolderEntity $folder): bool => !$folder->isTrashed());
    }

    public function filterTrashed(): static
    {
        return $this->withFilter(fn(WorkFolderEntity $folder): bool => $folder->isTrashed());
    }

    public function filterUnfiled(): static
    {
        return $this->withFilter(
            fn(WorkFolderEntity $folder): bool => $folder->getType() === WorkFolderType::PROJECT
                && $folder->getParent() === null
        );
    }

    public function filterActionable(): static
    {
        return $this;
    }

    public function filterByType(WorkFolderType $type): static
    {
        return $this->withFilter(fn(WorkFolderEntity $folder): bool => $folder->getType() === $type);
    }

    public function filterByTypes(array $types): static
    {
        return $this->withFilter(fn(WorkFolderEntity $folder): bool => in_array($folder->getType(), $types, true));
    }

    public function filterByStatus(WorkFolderStatus $status): static
    {
        return $this->withFilter(fn(WorkFolderEntity $folder): bool => $folder->getStatus() === $status);
    }

    public function search(string $query): static
    {
        $query = mb_strtolower(trim($query));
        if ($query === '') {
            return $this;
        }

        return $this->withFilter(
            fn(WorkFolderEntity $folder): bool => str_contains(mb_strtolower($folder->getName()), $query)
                || str_contains(mb_strtolower((string) $folder->getSummary()), $query)
                || array_filter(
                    $folder->getAncestors(),
                    fn(WorkFolderEntity $above): bool => str_contains(mb_strtolower($above->getName()), $query),
                ) !== []
        );
    }

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->withFilter(
            static function (WorkFolderEntity $folder) use ($start, $end): bool {
                if ($start && $folder->getCreatedAt() < $start) {
                    return false;
                }

                if ($end && $folder->getCreatedAt() > $end) {
                    return false;
                }

                return true;
            }
        );
    }

    public function sortByCreated(SortDirection $dir): static
    {
        $clone = clone $this;
        $clone->sort = $dir === SortDirection::ASC ? 'created_asc' : 'created_desc';
        return $clone;
    }

    public function sortByUpdated(SortDirection $dir): static
    {
        $clone = clone $this;
        $clone->sort = $dir === SortDirection::ASC ? 'updated_asc' : 'updated_desc';
        return $clone;
    }

    public function sortByName(SortDirection $dir): static
    {
        $clone = clone $this;
        $clone->sort = $dir === SortDirection::ASC ? 'name_asc' : 'name_desc';
        return $clone;
    }

    public function startingAfter(WorkFolderEntity $cursor): Iterator
    {
        $folders = $this->allWithoutLimit();
        $index = $this->indexOf($folders, $cursor);

        if ($index === null) {
            return new ArrayIterator([]);
        }

        return new ArrayIterator(array_slice(
            $folders,
            $index + 1,
            $this->limit
        ));
    }

    public function endingBefore(WorkFolderEntity $cursor): Iterator
    {
        $folders = $this->allWithoutLimit();
        $index = $this->indexOf($folders, $cursor);

        if ($index === null) {
            return new ArrayIterator([]);
        }

        $limit = $this->limit ?? $index;
        return new ArrayIterator(array_slice(
            $folders,
            max(0, $index - $limit),
            $limit
        ));
    }

    public function recentFirst(): Iterator
    {
        return $this->sortByUpdated(SortDirection::DESC)->getIterator();
    }

    public function getIterator(): Iterator
    {
        $folders = array_values(array_filter(
            $this->folders,
            fn(WorkFolderEntity $folder): bool => $this->passes($folder)
        ));

        usort($folders, function (WorkFolderEntity $a, WorkFolderEntity $b): int {
            return match ($this->sort) {
                'created_asc' => $a->getCreatedAt() <=> $b->getCreatedAt(),
                'created_desc' => $b->getCreatedAt() <=> $a->getCreatedAt(),
                'updated_asc' => ($a->getUpdatedAt() ?: $a->getCreatedAt()) <=> ($b->getUpdatedAt() ?: $b->getCreatedAt()),
                'updated_desc' => ($b->getUpdatedAt() ?: $b->getCreatedAt()) <=> ($a->getUpdatedAt() ?: $a->getCreatedAt()),
                'name_asc' => $a->getName() <=> $b->getName(),
                'name_desc' => $b->getName() <=> $a->getName(),
                default => 0,
            };
        });

        if ($this->limit !== null) {
            $folders = array_slice($folders, 0, $this->limit);
        }

        return new ArrayIterator($folders);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->folders = array_slice($this->folders, $start, $size, true);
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

    private function passes(WorkFolderEntity $folder): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($folder)) {
                return false;
            }
        }

        return true;
    }

    private function key(Id $id): string
    {
        return (string) $id->getValue();
    }

    /**
     * @return array<int,WorkFolderEntity>
     */
    private function allWithoutLimit(): array
    {
        $clone = clone $this;
        $clone->limit = null;

        return iterator_to_array($clone->getIterator(), false);
    }

    /**
     * @param array<int,WorkFolderEntity> $folders
     */
    private function indexOf(array $folders, WorkFolderEntity $cursor): ?int
    {
        foreach ($folders as $index => $folder) {
            if ($folder->getId()->equals($cursor->getId())) {
                return $index;
            }
        }

        return null;
    }
}

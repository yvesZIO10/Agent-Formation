<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderContactNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;

final class InMemoryWorkFolderContactRepository implements WorkFolderContactRepositoryInterface
{
    /** @var array<string,WorkFolderContactEntity> */
    private array $contacts = [];

    /** @var array<int,callable(WorkFolderContactEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;
    private ?string $sort = null;

    public function add(WorkFolderContactEntity $contact): static
    {
        $this->contacts[$this->key($contact->getId())] = $contact;
        return $this;
    }

    public function remove(WorkFolderContactEntity $contact): static
    {
        unset($this->contacts[$this->key($contact->getId())]);
        return $this;
    }

    public function ofId(Id $id): WorkFolderContactEntity
    {
        $key = $this->key($id);
        if (!isset($this->contacts[$key])) {
            throw new WorkFolderContactNotFoundException($id);
        }

        return $this->contacts[$key];
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->withFilter(
            fn(WorkFolderContactEntity $contact): bool => $contact->getFolder()->getId()->equals($folder->getId())
        );
    }

    public function sortByCreated(SortDirection $dir): static
    {
        $copy = clone $this;
        $copy->sort = $dir->value;
        return $copy;
    }

    public function recentFirst(): Iterator
    {
        yield from $this->sortByCreated(SortDirection::DESC);
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        $copy = clone $this;
        $copy->limit = $maxResults->value;
        return $copy;
    }

    public function count(): int
    {
        return count($this->filtered());
    }

    public function slice(int $start, int $size = 20): static
    {
        $copy = clone $this;
        $copy->contacts = array_slice($this->contacts, $start, $size, true);
        return $copy;
    }

    public function flush(): void
    {
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->filtered());
    }

    private function withFilter(callable $filter): static
    {
        $copy = clone $this;
        $copy->filters[] = $filter;
        return $copy;
    }

    /**
     * @return WorkFolderContactEntity[]
     */
    private function filtered(): array
    {
        $contacts = array_values(array_filter(
            $this->contacts,
            fn(WorkFolderContactEntity $contact): bool => $this->passes($contact)
        ));

        if ($this->sort === SortDirection::DESC->value) {
            usort($contacts, fn(WorkFolderContactEntity $a, WorkFolderContactEntity $b): int => $b->getCreatedAt() <=> $a->getCreatedAt());
        } elseif ($this->sort === SortDirection::ASC->value) {
            usort($contacts, fn(WorkFolderContactEntity $a, WorkFolderContactEntity $b): int => $a->getCreatedAt() <=> $b->getCreatedAt());
        }

        if ($this->limit !== null) {
            $contacts = array_slice($contacts, 0, $this->limit);
        }

        return $contacts;
    }

    private function passes(WorkFolderContactEntity $contact): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($contact)) {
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

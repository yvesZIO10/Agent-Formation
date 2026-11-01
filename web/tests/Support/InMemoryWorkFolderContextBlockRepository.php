<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Shared\Domain\ValueObjects\MaxResults;
use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderContextBlockRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryWorkFolderContextBlockRepository implements WorkFolderContextBlockRepositoryInterface
{
    /** @var array<string,WorkFolderContextBlockEntity> */
    private array $blocks = [];

    /** @var array<int,callable(WorkFolderContextBlockEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    public function add(WorkFolderContextBlockEntity $block): static
    {
        $this->blocks[$block->getSourceKey()] = $block;

        return $this;
    }

    public function remove(WorkFolderContextBlockEntity $block): static
    {
        unset($this->blocks[$block->getSourceKey()]);

        return $this;
    }

    public function ofSourceKey(string $sourceKey): ?WorkFolderContextBlockEntity
    {
        return $this->blocks[$sourceKey] ?? null;
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->withFilter(
            fn(WorkFolderContextBlockEntity $block): bool => $block->getFolder()->getId()->equals($folder->getId())
        );
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->withFilter(
            fn(WorkFolderContextBlockEntity $block): bool => $block->getWorkspace()->getId()->equals($workspace->getId())
        );
    }

    public function excludeExternalManagedSources(): static
    {
        return $this->withFilter(
            static fn(WorkFolderContextBlockEntity $block): bool => $block->getSourceType() !== 'sharepoint_import'
        );
    }

    public function hashMapForFolder(WorkFolderEntity $folder): array
    {
        $map = [];
        foreach ($this->filterByFolder($folder) as $block) {
            $map[$block->getSourceKey()] = $block->getContentHash();
        }

        return $map;
    }

    public function obsoleteForFolder(WorkFolderEntity $folder, array $sourceKeys): array
    {
        $sourceKeys = array_flip($sourceKeys);
        $obsolete = [];

        foreach ($this->filterByFolder($folder) as $block) {
            if ($block->getSourceType() !== 'sharepoint_import' && !isset($sourceKeys[$block->getSourceKey()])) {
                $obsolete[] = $block;
            }
        }

        return $obsolete;
    }

    public function recentFirst(): Iterator
    {
        return $this->getIterator();
    }

    public function getIterator(): Iterator
    {
        $blocks = array_values(array_filter(
            $this->blocks,
            fn(WorkFolderContextBlockEntity $block): bool => $this->passes($block)
        ));

        usort(
            $blocks,
            static fn(WorkFolderContextBlockEntity $a, WorkFolderContextBlockEntity $b): int =>
                $b->getIndexedAt() <=> $a->getIndexedAt()
        );

        if ($this->limit !== null) {
            $blocks = array_slice($blocks, 0, $this->limit);
        }

        return new ArrayIterator($blocks);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->blocks = array_slice($this->blocks, $start, $size, true);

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

    private function passes(WorkFolderContextBlockEntity $block): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($block)) {
                return false;
            }
        }

        return true;
    }
}

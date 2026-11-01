<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\Exceptions\LearningMasterySnapshotNotFoundException;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;

final class InMemoryLearningMasterySnapshotRepository implements LearningMasterySnapshotRepositoryInterface
{
    /** @var array<string,LearningMasterySnapshotEntity> */
    private array $snapshots = [];

    /** @var array<int,callable(LearningMasterySnapshotEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    public function add(LearningMasterySnapshotEntity $snapshot): static
    {
        $this->snapshots[(string) $snapshot->getId()->getValue()] = $snapshot;
        return $this;
    }

    public function remove(LearningMasterySnapshotEntity $snapshot): static
    {
        unset($this->snapshots[(string) $snapshot->getId()->getValue()]);
        return $this;
    }

    public function ofId(Id $id): LearningMasterySnapshotEntity
    {
        $key = (string) $id->getValue();

        if (!isset($this->snapshots[$key])) {
            throw new LearningMasterySnapshotNotFoundException($id);
        }

        return $this->snapshots[$key];
    }

    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->withFilter(fn(LearningMasterySnapshotEntity $snapshot): bool => $snapshot->getGoal()->getId()->equals($goal->getId()));
    }

    public function filterByTargetKey(string $targetKey): static
    {
        return $this->withFilter(fn(LearningMasterySnapshotEntity $snapshot): bool => $snapshot->getTargetKey() === trim($targetKey));
    }

    public function getIterator(): Iterator
    {
        $snapshots = array_values(array_filter(
            $this->snapshots,
            fn(LearningMasterySnapshotEntity $snapshot): bool => $this->passes($snapshot)
        ));

        if ($this->limit !== null) {
            $snapshots = array_slice($snapshots, 0, $this->limit);
        }

        return new ArrayIterator($snapshots);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->snapshots = array_slice($this->snapshots, $start, $size, true);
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

    private function passes(LearningMasterySnapshotEntity $snapshot): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($snapshot)) {
                return false;
            }
        }

        return true;
    }
}

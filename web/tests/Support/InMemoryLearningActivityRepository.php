<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningActivityNotFoundException;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;

final class InMemoryLearningActivityRepository implements LearningActivityRepositoryInterface
{
    /** @var array<string,LearningActivityEntity> */
    private array $activities = [];

    /** @var array<int,callable(LearningActivityEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private bool $manualOrder = false;

    public function add(LearningActivityEntity $activity): static
    {
        $this->activities[(string) $activity->getId()->getValue()] = $activity;
        return $this;
    }

    public function remove(LearningActivityEntity $activity): static
    {
        unset($this->activities[(string) $activity->getId()->getValue()]);
        return $this;
    }

    public function ofId(Id $id): LearningActivityEntity
    {
        $key = (string) $id->getValue();

        if (!isset($this->activities[$key])) {
            throw new LearningActivityNotFoundException($id);
        }

        return $this->activities[$key];
    }

    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->withFilter(fn(LearningActivityEntity $activity): bool => $activity->getGoal()->getId()->equals($goal->getId()));
    }

    public function filterBySession(CoachSessionEntity $session): static
    {
        return $this->withFilter(fn(LearningActivityEntity $activity): bool => $activity->getSession()->getId()->equals($session->getId()));
    }

    public function filterByStatus(LearningActivityStatus $status): static
    {
        return $this->withFilter(fn(LearningActivityEntity $activity): bool => $activity->getStatus() === $status);
    }

    public function manualOrder(): static
    {
        $clone = clone $this;
        $clone->manualOrder = true;
        return $clone;
    }

    public function getIterator(): Iterator
    {
        $activities = array_values(array_filter(
            $this->activities,
            fn(LearningActivityEntity $activity): bool => $this->passes($activity)
        ));

        if ($this->manualOrder) {
            usort($activities, fn(LearningActivityEntity $a, LearningActivityEntity $b): int => $a->getPosition() <=> $b->getPosition());
        }

        if ($this->limit !== null) {
            $activities = array_slice($activities, 0, $this->limit);
        }

        return new ArrayIterator($activities);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->activities = array_slice($this->activities, $start, $size, true);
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

    private function passes(LearningActivityEntity $activity): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($activity)) {
                return false;
            }
        }

        return true;
    }
}

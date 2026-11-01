<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningActivityAttemptNotFoundException;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;

final class InMemoryLearningActivityAttemptRepository implements LearningActivityAttemptRepositoryInterface
{
    /** @var array<string,LearningActivityAttemptEntity> */
    private array $attempts = [];

    /** @var array<int,callable(LearningActivityAttemptEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private bool $recentFirst = false;

    public function add(LearningActivityAttemptEntity $attempt): static
    {
        $this->attempts[(string) $attempt->getId()->getValue()] = $attempt;
        return $this;
    }

    public function remove(LearningActivityAttemptEntity $attempt): static
    {
        unset($this->attempts[(string) $attempt->getId()->getValue()]);
        return $this;
    }

    public function ofId(Id $id): LearningActivityAttemptEntity
    {
        $key = (string) $id->getValue();

        if (!isset($this->attempts[$key])) {
            throw new LearningActivityAttemptNotFoundException($id);
        }

        return $this->attempts[$key];
    }

    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->withFilter(fn(LearningActivityAttemptEntity $attempt): bool => $attempt->getGoal()->getId()->equals($goal->getId()));
    }

    public function filterBySession(CoachSessionEntity $session): static
    {
        return $this->withFilter(fn(LearningActivityAttemptEntity $attempt): bool => $attempt->getSession()->getId()->equals($session->getId()));
    }

    public function filterByActivity(LearningActivityEntity $activity): static
    {
        return $this->withFilter(fn(LearningActivityAttemptEntity $attempt): bool => $attempt->getActivity()->getId()->equals($activity->getId()));
    }

    public function recentFirst(): static
    {
        $clone = clone $this;
        $clone->recentFirst = true;
        return $clone;
    }

    public function getIterator(): Iterator
    {
        $attempts = array_values(array_filter(
            $this->attempts,
            fn(LearningActivityAttemptEntity $attempt): bool => $this->passes($attempt)
        ));

        if ($this->recentFirst) {
            usort(
                $attempts,
                fn(LearningActivityAttemptEntity $a, LearningActivityAttemptEntity $b): int =>
                    $b->getCreatedAt()->getTimestamp() <=> $a->getCreatedAt()->getTimestamp()
            );
        }

        if ($this->limit !== null) {
            $attempts = array_slice($attempts, 0, $this->limit);
        }

        return new ArrayIterator($attempts);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->attempts = array_slice($this->attempts, $start, $size, true);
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

    private function passes(LearningActivityAttemptEntity $attempt): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($attempt)) {
                return false;
            }
        }

        return true;
    }
}

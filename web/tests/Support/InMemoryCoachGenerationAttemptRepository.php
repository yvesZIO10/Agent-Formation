<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Progression\Domain\Entities\CoachGenerationAttemptEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachGenerationAttemptRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationStatus;
use Shared\Domain\ValueObjects\MaxResults;

final class InMemoryCoachGenerationAttemptRepository implements CoachGenerationAttemptRepositoryInterface
{
    /** @var array<string,CoachGenerationAttemptEntity> */
    private array $attempts = [];

    /** @var list<callable(CoachGenerationAttemptEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private bool $recentFirst = false;

    public function add(CoachGenerationAttemptEntity $attempt): static
    {
        $this->attempts[(string) $attempt->getId()->getValue()] = $attempt;
        return $this;
    }

    public function remove(CoachGenerationAttemptEntity $attempt): static
    {
        unset($this->attempts[(string) $attempt->getId()->getValue()]);
        return $this;
    }

    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->withFilter(
            fn(CoachGenerationAttemptEntity $attempt): bool => $attempt->getGoal()->getId()->equals($goal->getId())
        );
    }

    public function filterByStatus(CoachGenerationStatus $status): static
    {
        return $this->withFilter(
            static fn(CoachGenerationAttemptEntity $attempt): bool => $attempt->getStatus() === $status
        );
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
            fn(CoachGenerationAttemptEntity $attempt): bool => $this->passes($attempt)
        ));

        if ($this->recentFirst) {
            usort(
                $attempts,
                static fn(CoachGenerationAttemptEntity $a, CoachGenerationAttemptEntity $b): int =>
                    $b->getCreatedAt() <=> $a->getCreatedAt()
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

    private function passes(CoachGenerationAttemptEntity $attempt): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($attempt)) {
                return false;
            }
        }

        return true;
    }
}

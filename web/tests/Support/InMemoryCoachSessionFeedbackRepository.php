<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\CoachSessionFeedbackEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachSessionFeedbackRepositoryInterface;
use Shared\Domain\ValueObjects\MaxResults;

final class InMemoryCoachSessionFeedbackRepository implements CoachSessionFeedbackRepositoryInterface
{
    /** @var array<string,CoachSessionFeedbackEntity> */
    private array $feedback = [];

    /** @var array<int,callable(CoachSessionFeedbackEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private bool $recentFirst = false;

    public function add(CoachSessionFeedbackEntity $feedback): static
    {
        $this->feedback[(string) $feedback->getId()->getValue()] = $feedback;

        return $this;
    }

    public function remove(CoachSessionFeedbackEntity $feedback): static
    {
        unset($this->feedback[(string) $feedback->getId()->getValue()]);

        return $this;
    }

    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->withFilter(
            fn(CoachSessionFeedbackEntity $feedback): bool => $feedback->getGoal()->getId()->equals($goal->getId())
        );
    }

    public function filterBySession(CoachSessionEntity $session): static
    {
        return $this->withFilter(
            fn(CoachSessionFeedbackEntity $feedback): bool => $feedback->getSession()->getId()->equals($session->getId())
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
        $feedback = array_values(array_filter(
            $this->feedback,
            fn(CoachSessionFeedbackEntity $item): bool => $this->passes($item)
        ));

        if ($this->recentFirst) {
            usort(
                $feedback,
                fn(CoachSessionFeedbackEntity $a, CoachSessionFeedbackEntity $b): int => $b->getCreatedAt() <=> $a->getCreatedAt()
            );
        }

        if ($this->limit !== null) {
            $feedback = array_slice($feedback, 0, $this->limit);
        }

        return new ArrayIterator($feedback);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->feedback = array_slice($this->feedback, $start, $size, true);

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

    private function passes(CoachSessionFeedbackEntity $feedback): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($feedback)) {
                return false;
            }
        }

        return true;
    }
}

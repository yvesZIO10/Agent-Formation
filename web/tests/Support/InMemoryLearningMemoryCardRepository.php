<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use DateTimeInterface;
use Iterator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\Exceptions\LearningMemoryCardNotFoundException;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;

final class InMemoryLearningMemoryCardRepository implements LearningMemoryCardRepositoryInterface
{
    /** @var array<string,LearningMemoryCardEntity> */
    private array $cards = [];

    /** @var array<int,callable(LearningMemoryCardEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private bool $nextReviewFirst = false;

    public function add(LearningMemoryCardEntity $card): static
    {
        $this->cards[(string) $card->getId()->getValue()] = $card;
        return $this;
    }

    public function remove(LearningMemoryCardEntity $card): static
    {
        unset($this->cards[(string) $card->getId()->getValue()]);
        return $this;
    }

    public function ofId(Id $id): LearningMemoryCardEntity
    {
        $key = (string) $id->getValue();

        if (!isset($this->cards[$key])) {
            throw new LearningMemoryCardNotFoundException($id);
        }

        return $this->cards[$key];
    }

    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->withFilter(fn(LearningMemoryCardEntity $card): bool => $card->getGoal()->getId()->equals($goal->getId()));
    }

    public function filterBySession(CoachSessionEntity $session): static
    {
        return $this->withFilter(
            fn(LearningMemoryCardEntity $card): bool => $card->getSourceSession()?->getId()->equals($session->getId()) === true
        );
    }

    public function dueBefore(DateTimeInterface $date): static
    {
        return $this->withFilter(
            fn(LearningMemoryCardEntity $card): bool =>
                $card->getNextReviewAt() !== null && $card->getNextReviewAt() <= $date
        );
    }

    public function nextReviewFirst(): static
    {
        $clone = clone $this;
        $clone->nextReviewFirst = true;
        return $clone;
    }

    public function getIterator(): Iterator
    {
        $cards = array_values(array_filter(
            $this->cards,
            fn(LearningMemoryCardEntity $card): bool => $this->passes($card)
        ));

        if ($this->nextReviewFirst) {
            usort(
                $cards,
                fn(LearningMemoryCardEntity $a, LearningMemoryCardEntity $b): int =>
                    ($a->getNextReviewAt()?->getTimestamp() ?? PHP_INT_MAX)
                    <=> ($b->getNextReviewAt()?->getTimestamp() ?? PHP_INT_MAX)
            );
        }

        if ($this->limit !== null) {
            $cards = array_slice($cards, 0, $this->limit);
        }

        return new ArrayIterator($cards);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->cards = array_slice($this->cards, $start, $size, true);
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

    private function passes(LearningMemoryCardEntity $card): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($card)) {
                return false;
            }
        }

        return true;
    }
}

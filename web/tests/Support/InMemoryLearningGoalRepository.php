<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningGoalNotFoundException;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\GoalType;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryLearningGoalRepository implements LearningGoalRepositoryInterface
{
    /** @var array<string,LearningGoalEntity> */
    private array $goals = [];

    /** @var array<int,callable(LearningGoalEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private ?string $sort = null;

    public function add(LearningGoalEntity $goal): static
    {
        $this->goals[(string) $goal->getId()->getValue()] = $goal;
        return $this;
    }

    public function remove(LearningGoalEntity $goal): static
    {
        unset($this->goals[(string) $goal->getId()->getValue()]);
        return $this;
    }

    public function ofId(Id $id): LearningGoalEntity
    {
        $key = (string) $id->getValue();
        if (!isset($this->goals[$key])) {
            throw new LearningGoalNotFoundException($id);
        }

        return $this->goals[$key];
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->withFilter(fn(LearningGoalEntity $goal): bool => $goal->getWorkspace()->getId()->equals($workspace->getId()));
    }

    public function filterByUser(UserEntity $user): static
    {
        return $this->withFilter(fn(LearningGoalEntity $goal): bool => $goal->getUser()->getId()->equals($user->getId()));
    }

    public function filterByStatus(GoalStatus $status): static
    {
        return $this->withFilter(fn(LearningGoalEntity $goal): bool => $goal->getStatus() === $status);
    }

    public function filterByType(GoalType $type): static
    {
        return $this->withFilter(fn(LearningGoalEntity $goal): bool => $goal->getGoalType() === $type);
    }

    public function sortByCreated(SortDirection $dir): static
    {
        $clone = clone $this;
        $clone->sort = $dir === SortDirection::DESC ? 'created_desc' : 'created_asc';

        return $clone;
    }

    public function getIterator(): Iterator
    {
        $goals = array_values(array_filter($this->goals, fn(LearningGoalEntity $goal): bool => $this->passes($goal)));
        usort($goals, fn(LearningGoalEntity $a, LearningGoalEntity $b): int => match ($this->sort) {
            'created_desc' => $b->getCreatedAt() <=> $a->getCreatedAt(),
            'created_asc' => $a->getCreatedAt() <=> $b->getCreatedAt(),
            default => 0,
        });

        if ($this->limit !== null) {
            $goals = array_slice($goals, 0, $this->limit);
        }

        return new ArrayIterator($goals);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->goals = array_slice($this->goals, $start, $size, true);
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

    private function passes(LearningGoalEntity $goal): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($goal)) {
                return false;
            }
        }

        return true;
    }
}

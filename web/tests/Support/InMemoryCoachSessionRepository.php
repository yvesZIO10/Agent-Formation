<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use DateTimeInterface;
use Iterator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\CoachSessionNotFoundException;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryCoachSessionRepository implements CoachSessionRepositoryInterface
{
    /** @var array<string,CoachSessionEntity> */
    private array $sessions = [];

    /** @var array<int,callable(CoachSessionEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private ?string $sort = null;

    public function add(CoachSessionEntity $session): static
    {
        $this->sessions[(string) $session->getId()->getValue()] = $session;
        return $this;
    }

    public function remove(CoachSessionEntity $session): static
    {
        unset($this->sessions[(string) $session->getId()->getValue()]);
        return $this;
    }

    public function ofId(Id $id): CoachSessionEntity
    {
        $key = (string) $id->getValue();
        if (!isset($this->sessions[$key])) {
            throw new CoachSessionNotFoundException($id);
        }

        return $this->sessions[$key];
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->withFilter(fn(CoachSessionEntity $session): bool => $session->getWorkspace()->getId()->equals($workspace->getId()));
    }

    public function filterByUser(UserEntity $user): static
    {
        return $this->withFilter(fn(CoachSessionEntity $session): bool => $session->getUser()->getId()->equals($user->getId()));
    }

    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->withFilter(fn(CoachSessionEntity $session): bool => $session->getGoal()->getId()->equals($goal->getId()));
    }

    public function filterByStatus(CoachSessionStatus $status): static
    {
        return $this->withFilter(fn(CoachSessionEntity $session): bool => $session->getStatus() === $status);
    }

    public function generatedBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->withFilter(
            static function (CoachSessionEntity $session) use ($start, $end): bool {
                if ($start && $session->getGeneratedAt() < $start) {
                    return false;
                }

                if ($end && $session->getGeneratedAt() > $end) {
                    return false;
                }

                return true;
            }
        );
    }

    public function filterByMinRelevance(int $min): static
    {
        return $this->withFilter(fn(CoachSessionEntity $session): bool => ($session->getRelevanceScore() ?? 0) >= $min);
    }

    public function sumMonthlyCost(WorkspaceEntity $workspace, DateTimeInterface $monthStart): float
    {
        $total = 0.0;
        foreach ($this->filterByWorkspace($workspace)->generatedBetween($monthStart, null) as $session) {
            $total += (float) ($session->getContent()['quality_metrics']['total_ai_cost'] ?? 0.0);
        }
        return $total;
    }

    public function sortByGenerated(SortDirection $dir): static
    {
        $clone = clone $this;
        $clone->sort = $dir === SortDirection::DESC ? 'generated_desc' : 'generated_asc';
        return $clone;
    }

    public function getIterator(): Iterator
    {
        $sessions = array_values(array_filter($this->sessions, fn(CoachSessionEntity $session): bool => $this->passes($session)));
        usort($sessions, fn(CoachSessionEntity $a, CoachSessionEntity $b): int => match ($this->sort) {
            'generated_desc' => $b->getGeneratedAt() <=> $a->getGeneratedAt(),
            'generated_asc' => $a->getGeneratedAt() <=> $b->getGeneratedAt(),
            default => 0,
        });

        if ($this->limit !== null) {
            $sessions = array_slice($sessions, 0, $this->limit);
        }

        return new ArrayIterator($sessions);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->sessions = array_slice($this->sessions, $start, $size, true);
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

    private function passes(CoachSessionEntity $session): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($session)) {
                return false;
            }
        }

        return true;
    }
}

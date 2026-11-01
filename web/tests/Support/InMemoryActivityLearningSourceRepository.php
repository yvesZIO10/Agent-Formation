<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use DateTimeInterface;
use Iterator;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Repositories\ActivityLearningSourceRepositoryInterface;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryActivityLearningSourceRepository implements ActivityLearningSourceRepositoryInterface
{
    /** @var array<string,ActivityLearningSourceEntity> */
    private array $sources = [];

    /** @var array<int,callable(ActivityLearningSourceEntity):bool> */
    private array $filters = [];

    private ?int $limit = null;

    private ?string $sort = null;

    public function add(ActivityLearningSourceEntity $source): static
    {
        $this->sources[(string) $source->getId()->getValue()] = $source;
        return $this;
    }

    public function remove(ActivityLearningSourceEntity $source): static
    {
        unset($this->sources[(string) $source->getId()->getValue()]);
        return $this;
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->withFilter(fn(ActivityLearningSourceEntity $source): bool => $source->getWorkspace()->getId()->equals($workspace->getId()));
    }

    public function filterByUser(UserEntity $user): static
    {
        return $this->withFilter(fn(ActivityLearningSourceEntity $source): bool => $source->getUser()->getId()->equals($user->getId()));
    }

    public function filterByType(ActivityLearningSourceType $type): static
    {
        return $this->withFilter(fn(ActivityLearningSourceEntity $source): bool => $source->getSourceType() === $type);
    }

    public function excludeSensitivity(SensitivityLevel $sensitivityLevel): static
    {
        return $this->withFilter(fn(ActivityLearningSourceEntity $source): bool => $source->getSensitivityLevel() !== $sensitivityLevel);
    }

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->withFilter(
            static function (ActivityLearningSourceEntity $source) use ($start, $end): bool {
                if ($start && $source->getCreatedAt() < $start) {
                    return false;
                }

                if ($end && $source->getCreatedAt() > $end) {
                    return false;
                }

                return true;
            }
        );
    }

    public function sortByCreated(SortDirection $dir): static
    {
        $clone = clone $this;
        $clone->sort = $dir === SortDirection::DESC ? 'created_desc' : 'created_asc';
        return $clone;
    }

    public function getIterator(): Iterator
    {
        $sources = array_values(array_filter($this->sources, fn(ActivityLearningSourceEntity $source): bool => $this->passes($source)));
        usort($sources, fn(ActivityLearningSourceEntity $a, ActivityLearningSourceEntity $b): int => match ($this->sort) {
            'created_desc' => $b->getCreatedAt() <=> $a->getCreatedAt(),
            'created_asc' => $a->getCreatedAt() <=> $b->getCreatedAt(),
            default => 0,
        });

        if ($this->limit !== null) {
            $sources = array_slice($sources, 0, $this->limit);
        }

        return new ArrayIterator($sources);
    }

    public function slice(int $start, int $size = 20): static
    {
        $clone = clone $this;
        $clone->sources = array_slice($this->sources, $start, $size, true);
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

    private function passes(ActivityLearningSourceEntity $source): bool
    {
        foreach ($this->filters as $filter) {
            if (!$filter($source)) {
                return false;
            }
        }

        return true;
    }
}

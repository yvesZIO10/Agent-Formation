<?php

declare(strict_types=1);

namespace Tests\Support;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\SortParameter;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Visibility;
use ArrayIterator;
use DateTimeInterface;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryLibraryItemRepository implements LibraryItemRepositoryInterface
{
    /** @var array<string,AbstractLibraryItemEntity> */
    private array $items = [];

    public function add(AbstractLibraryItemEntity $item): self
    {
        $this->items[(string) $item->getId()->getValue()] = $item;

        return $this;
    }

    public function remove(AbstractLibraryItemEntity $item): self
    {
        unset($this->items[(string) $item->getId()->getValue()]);

        return $this;
    }

    public function ofId(Id $id): AbstractLibraryItemEntity
    {
        $key = (string) $id->getValue();
        if (!isset($this->items[$key])) {
            throw new LibraryItemNotFoundException($id);
        }

        return $this->items[$key];
    }

    public function ofExternalId(ExternalId $externalId): AbstractLibraryItemEntity
    {
        foreach ($this->items as $item) {
            if ((string) $item->getExternalId()->value === (string) $externalId->value) {
                return $item;
            }
        }

        throw new LibraryItemNotFoundException($externalId);
    }

    public function filterByUser(Id|UserEntity $user, Visibility|Id|WorkspaceEntity $visibility = Visibility::PRIVATE): static
    {
        return $this;
    }

    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        return $this;
    }

    public function filterPublic(): static
    {
        $clone = clone $this;
        $clone->items = array_filter(
            $clone->items,
            static fn(AbstractLibraryItemEntity $item): bool => $item->getVisibility() === Visibility::PUBLIC,
        );
        return $clone;
    }

    public function filterById(Id|array $ids): static
    {
        $ids = $ids instanceof Id ? [$ids] : $ids;
        $allowed = array_fill_keys(array_map(static fn(Id $id): string => (string) $id, $ids), true);
        $clone = clone $this;
        $clone->items = array_filter(
            $clone->items,
            static fn(AbstractLibraryItemEntity $item): bool => isset($allowed[(string) $item->getId()]),
        );
        return $clone;
    }

    public function filterByState(State ...$states): static
    {
        return $this;
    }

    public function filterByType(ItemType $type): static
    {
        return $this;
    }

    public function filterByCommunity(): static
    {
        return $this;
    }

    public function filterByPinned(): static
    {
        $clone = clone $this;
        $clone->items = array_filter(
            $clone->items,
            static fn(AbstractLibraryItemEntity $item): bool => $item->isPinned()
        );

        return $clone;
    }

    public function filterByModel(Model $model): static
    {
        return $this;
    }

    public function excludeMetaKey(string $key): static
    {
        return $this;
    }

    public function filterTrashed(): static
    {
        $clone = clone $this;
        $clone->items = array_filter($clone->items, static fn (AbstractLibraryItemEntity $item): bool => $item->isTrashed());

        return $clone;
    }

    public function withMetaKey(string $key): static
    {
        $clone = clone $this;
        $clone->items = array_filter($clone->items, static fn (AbstractLibraryItemEntity $item): bool => $item->getMeta($key) !== null);

        return $clone;
    }

    public function filterByMetaValue(string $key, string $value): static
    {
        $clone = clone $this;
        $clone->items = array_filter(
            $clone->items,
            static fn(AbstractLibraryItemEntity $item): bool
                => (string) $item->getMeta($key) === $value
        );

        return $clone;
    }

    public function createdAfter(DateTimeInterface $date): static
    {
        return $this;
    }

    public function createdBefore(DateTimeInterface $date): static
    {
        return $this;
    }

    public function search(string $terms): static
    {
        return $this;
    }

    public function filterByMemoryHash(string $hash): static
    {
        // Clone, comme filterById() et comme le depot Doctrine : un filtre ne
        // doit pas amputer le jeu de donnees pour les appels suivants.
        $clone = clone $this;
        $clone->items = array_filter(
            $clone->items,
            static fn(AbstractLibraryItemEntity $item): bool => $item instanceof MemoryEntity
                && $item->getMemoryHash() === $hash
        );

        return $clone;
    }

    public function searchMemoryContent(string $terms): static
    {
        // Contrairement a search(), ce double filtre reellement : sinon un
        // test sur la recherche de souvenirs ne prouverait rien.
        $needle = mb_strtolower($terms);

        $clone = clone $this;
        $clone->items = array_filter(
            $clone->items,
            static function (AbstractLibraryItemEntity $item) use ($needle): bool {
                if (!$item instanceof MemoryEntity) {
                    return false;
                }

                return str_contains(
                    mb_strtolower((string) $item->getContent()->value),
                    $needle
                );
            }
        );

        return $clone;
    }

    public function excludeTemporary(): static
    {
        $this->items = array_filter(
            $this->items,
            static fn(AbstractLibraryItemEntity $item): bool => !$item->isTemporary()
        );

        return $this;
    }

    public function filterByPrivateSession(\Ai\Domain\ValueObjects\PrivateSessionId $session): static
    {
        $this->items = array_filter(
            $this->items,
            static fn(AbstractLibraryItemEntity $item): bool => $session->value !== null
                && $item->getPrivateSession()->equals($session)
        );

        return $this;
    }

    public function sort(SortDirection $dir, ?SortParameter $sortParameter = null): static
    {
        return $this;
    }

    public function startingAfter(AbstractLibraryItemEntity $cursor): Iterator
    {
        return $this->getIterator();
    }

    public function endingBefore(AbstractLibraryItemEntity $cursor): Iterator
    {
        return $this->getIterator();
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator(array_values($this->items));
    }

    public function slice(int $start, int $size = 20): self
    {
        return $this;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\ValueObjects\ConnectionState;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The 5.1 connections, kept in memory: filters return a narrowed copy, like Doctrine's. */
final class InMemoryConnectionRepository implements ConnectionRepositoryInterface
{
    /** @param list<ConnectionEntity> $items */
    public function __construct(public array $items = [])
    {
    }

    public function add(ConnectionEntity $connection): static
    {
        $this->items[] = $connection;
        return $this;
    }

    public function remove(ConnectionEntity $connection): static
    {
        $this->items = array_values(array_filter($this->items, fn ($c) => $c !== $connection));
        return $this;
    }

    public function reload(ConnectionEntity $connection): void
    {
    }

    public function ofId(Id $id): ConnectionEntity
    {
        foreach ($this->items as $c) {
            if ($c->getId()->equals($id)) {
                return $c;
            }
        }
        throw new ConnectionNotFoundException($id);
    }

    public function ofUser(ConnectorEntity $connector, WorkspaceEntity $workspace, UserEntity $user): ?ConnectionEntity
    {
        foreach ($this->items as $c) {
            if ($c->getConnector() === $connector && $c->getWorkspace() === $workspace && $c->getUser() === $user) {
                return $c;
            }
        }
        return null;
    }

    public function filterByConnector(Id|ConnectorEntity $connector): static
    {
        $id = $connector instanceof ConnectorEntity ? $connector->getId() : $connector;
        return $this->narrow(fn ($c) => $c->getConnector()->getId()->equals($id));
    }

    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        $id = $workspace instanceof WorkspaceEntity ? $workspace->getId() : $workspace;
        return $this->narrow(fn ($c) => $c->getWorkspace()->getId()->equals($id));
    }

    public function filterByUser(Id|UserEntity $user): static
    {
        $id = $user instanceof UserEntity ? $user->getId() : $user;
        return $this->narrow(fn ($c) => $c->getUser()->getId()->equals($id));
    }

    public function filterByState(ConnectionState $state): static
    {
        return $this->narrow(fn ($c) => $c->getState() === $state);
    }

    public function filterByRefreshDue(): static
    {
        return $this;
    }

    public function sort(SortDirection $dir): static
    {
        return $this;
    }

    public function startingAfter(ConnectionEntity $cursor): Traversable
    {
        return new ArrayIterator([]);
    }

    public function endingBefore(ConnectionEntity $cursor): Traversable
    {
        return new ArrayIterator([]);
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->items);
    }

    public function slice(int $start, int $size = 20): self
    {
        return new self(array_slice($this->items, $start, $size));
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

    private function narrow(callable $keep): static
    {
        // A view over the same list: what is added to the original later is not seen.
        $copy = clone $this;
        $copy->items = array_values(array_filter($this->items, $keep));
        return $copy;
    }
}

<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A heading of the company's catalogue (lot 6): « Comptabilité », and under
 * it « Factures » or « Clôture ». Two levels, no more: a sub-category has no
 * child. A name is taken once under the same parent, which the library checks.
 */
#[ORM\Entity]
#[ORM\Table(name: 'category')]
class CategoryEntity implements WorkspaceScoped
{
    public const NAME_MAX = 80;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    /** A category that goes takes its sub-categories with it. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'parent_id', onDelete: 'CASCADE')]
    private ?CategoryEntity $parent;

    #[ORM\Column(type: Types::STRING, length: self::NAME_MAX)]
    private string $name;

    #[ORM\Column(type: Types::INTEGER)]
    private int $position;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(WorkspaceEntity $workspace, string $name, int $position, ?CategoryEntity $parent = null)
    {
        if ($parent !== null && $parent->getParent() !== null) {
            throw new InvalidArgumentException('A sub-category has no sub-category.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->parent = $parent;
        $this->rename($name);
        $this->position = $position;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getParent(): ?CategoryEntity
    {
        return $this->parent;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function rename(string $name): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidArgumentException('A category has a name of ' . self::NAME_MAX . ' characters at most.');
        }
        $this->name = $name;
    }
}

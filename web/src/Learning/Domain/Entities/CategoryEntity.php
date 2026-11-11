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

/** A heading of the company's catalogue (lot 6): « Comptabilité », « Arrivée »… */
#[ORM\Entity]
#[ORM\Table(name: 'category')]
#[ORM\UniqueConstraint(columns: ['workspace_id', 'name'])]
class CategoryEntity implements WorkspaceScoped
{
    public const NAME_MAX = 80;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: self::NAME_MAX)]
    private string $name;

    #[ORM\Column(type: Types::INTEGER)]
    private int $position;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(WorkspaceEntity $workspace, string $name, int $position)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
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

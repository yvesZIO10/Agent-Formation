<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use Agent\Domain\ValueObjects\TrainingSoftware;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A software the company trains on (lot 6): what the catalogue is sorted by.
 * Made when a tutorial of it enters the library; a creator can rename it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'software')]
#[ORM\UniqueConstraint(columns: ['workspace_id', 'kind', 'name'])]
class SoftwareEntity implements WorkspaceScoped
{
    public const NAME_MAX = 120;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: 20, enumType: TrainingSoftware::class)]
    private TrainingSoftware $kind;

    #[ORM\Column(type: Types::STRING, length: self::NAME_MAX)]
    private string $name;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(WorkspaceEntity $workspace, TrainingSoftware $kind, string $name)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->kind = $kind;
        $this->rename($name);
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

    public function getKind(): TrainingSoftware
    {
        return $this->kind;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function rename(string $name): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidArgumentException('A software has a name of ' . self::NAME_MAX . ' characters at most.');
        }
        $this->name = $name;
    }
}

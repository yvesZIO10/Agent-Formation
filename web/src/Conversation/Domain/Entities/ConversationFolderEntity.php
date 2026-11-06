<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A folder of the creator, to sort their threads (the projects of the
 * reference design). As private as the threads it holds: only its owner sees it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_folder')]
#[ORM\Index(columns: ['workspace_id', 'owner_id'])]
class ConversationFolderEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'owner_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $owner;

    #[ORM\Column(type: Types::STRING, length: 100)]
    private string $name;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(WorkspaceEntity $workspace, UserEntity $owner, string $name)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->owner = $owner;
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

    public function getOwner(): UserEntity
    {
        return $this->owner;
    }

    public function isOwnedBy(UserEntity $user): bool
    {
        return (string) $this->owner->getId() === (string) $user->getId();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = mb_substr(trim($name), 0, 100);
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

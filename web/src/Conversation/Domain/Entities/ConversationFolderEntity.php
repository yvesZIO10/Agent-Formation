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

    // 65535: the TEXT of the migration (Version20261202100000); without a length, Doctrine expects LONGTEXT.
    #[ORM\Column(type: Types::TEXT, length: 65535, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::TEXT, length: 65535, nullable: true)]
    private ?string $instructions = null;

    /** @var list<string>|null */
    #[ORM\Column(name: 'kb_item_ids_json', type: Types::JSON, nullable: true)]
    private ?array $kbItemIds = null;

    #[ORM\Column(name: 'pinned_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $pinnedAt = null;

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

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function describe(?string $description): void
    {
        $clean = $description === null ? '' : mb_substr(trim($description), 0, 500);
        $this->description = $clean === '' ? null : $clean;
    }

    public function getInstructions(): ?string
    {
        return $this->instructions;
    }

    public function instruct(?string $instructions): void
    {
        $clean = $instructions === null ? '' : mb_substr(trim($instructions), 0, 8000);
        $this->instructions = $clean === '' ? null : $clean;
    }

    /** @return list<string> */
    public function getKbItemIds(): array
    {
        return is_array($this->kbItemIds) ? array_values($this->kbItemIds) : [];
    }

    /** @param list<string> $ids */
    public function setKbItemIds(array $ids): void
    {
        $clean = array_values(array_unique(array_filter(
            array_map(static fn(mixed $v): string => is_string($v) ? trim($v) : '', $ids),
            static fn(string $v): bool => $v !== '',
        )));
        $this->kbItemIds = $clean === [] ? null : array_slice($clean, 0, 50);
    }

    public function getPinnedAt(): ?DateTimeInterface
    {
        return $this->pinnedAt;
    }

    public function pin(bool $pinned): void
    {
        $this->pinnedAt = $pinned ? ($this->pinnedAt ?? new DateTimeImmutable()) : null;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

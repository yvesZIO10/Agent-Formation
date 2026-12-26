<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use Conversation\Domain\ValueObjects\ToolCallStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One line of the journal of the agent (AgentJournal): an action it did for someone, or that they refused. It stays when
 * the thread is deleted, and when the person leaves.
 */
#[ORM\Entity]
#[ORM\Table(name: 'agent_action')]
class AgentActionEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    /** Whom it acted for. */
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $user;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: true, onDelete: 'SET NULL')]
    private ?ConversationEntity $conversation;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $tool;

    /** What it acted on, in a few words. Empty when only its creator may know. */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $subject;

    #[ORM\Column(type: Types::STRING, enumType: ToolCallStatus::class, length: 16)]
    private ToolCallStatus $status;

    /** They clicked on a card for it. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $confirmed;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(ConversationToolCallEntity $call, UserEntity $user, ?string $subject)
    {
        $this->id = new Id();
        $this->conversation = $call->getConversation()->home();
        $this->workspace = $this->conversation->getWorkspace();
        $this->user = $user;
        $this->tool = $call->getName();
        $this->subject = $subject;
        $this->status = $call->getStatus();
        $this->confirmed = $call->getDecidedAt() !== null;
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

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getConversation(): ?ConversationEntity
    {
        return $this->conversation;
    }

    public function getTool(): string
    {
        return $this->tool;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getStatus(): ToolCallStatus
    {
        return $this->status;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

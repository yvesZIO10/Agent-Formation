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
 * A call of Claude to a tool, what it asked and what it got. A call that
 * needs a confirmation waits here, PENDING, until the creator clicks.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_tool_call')]
#[ORM\UniqueConstraint(columns: ['message_id', 'tool_use_id'])]
#[ORM\Index(columns: ['status'])]
class ConversationToolCallEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    /** The assistant message that holds the `tool_use` block. */
    #[ORM\ManyToOne(targetEntity: ConversationMessageEntity::class)]
    #[ORM\JoinColumn(name: 'message_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationMessageEntity $message;

    #[ORM\Column(name: 'tool_use_id', type: Types::STRING, length: 64)]
    private string $toolUseId;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $name;

    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $input;

    #[ORM\Column(type: Types::STRING, enumType: ToolCallStatus::class, length: 16)]
    private ToolCallStatus $status;

    /** @var array<string,mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $result = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'decided_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $decidedBy = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $decidedAt = null;

    /** Credits put aside for this action while it runs (Credits::reserve). */
    #[ORM\Column(name: 'credits_reserved', type: Types::FLOAT, options: ['default' => 0])]
    private float $creditsReserved = 0.0;

    /** @param array<string,mixed> $input */
    public function __construct(
        ConversationMessageEntity $message,
        string $toolUseId,
        string $name,
        array $input,
        bool $needsConfirmation,
    ) {
        $this->id = new Id();
        $this->conversation = $message->getConversation();
        $this->workspace = $this->conversation->getWorkspace();
        $this->message = $message;
        $this->toolUseId = $toolUseId;
        $this->name = $name;
        $this->input = $input;
        $this->status = $needsConfirmation ? ToolCallStatus::PENDING : ToolCallStatus::RUNNING;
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

    public function getConversation(): ConversationEntity
    {
        return $this->conversation;
    }

    public function getMessage(): ConversationMessageEntity
    {
        return $this->message;
    }

    public function getToolUseId(): string
    {
        return $this->toolUseId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return array<string,mixed> */
    public function getInput(): array
    {
        return $this->input;
    }

    public function getStatus(): ToolCallStatus
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === ToolCallStatus::PENDING;
    }

    /** @return array<string,mixed>|null */
    public function getResult(): ?array
    {
        return $this->result;
    }

    /** @param array<string,mixed> $result */
    public function complete(array $result, bool $failed = false): void
    {
        $this->result = $result;
        $this->status = $failed ? ToolCallStatus::FAILED : ToolCallStatus::DONE;
    }

    /** Given to helpers: open until complete(). */
    public function delegate(): void
    {
        $this->status = ToolCallStatus::DELEGATED;
    }

    /** What was put aside for it is given back, once. */
    public function unreserve(): float
    {
        [$credits, $this->creditsReserved] = [$this->creditsReserved, 0.0];

        return $credits;
    }

    /** Who clicked, and when: written by SQL, once (ConversationTurns::mark). */
    public function getDecidedBy(): ?UserEntity
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): ?DateTimeInterface
    {
        return $this->decidedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

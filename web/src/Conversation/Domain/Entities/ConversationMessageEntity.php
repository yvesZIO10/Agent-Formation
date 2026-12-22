<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\MessageStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One message, in the content blocks of the Messages API: what goes back to
 * Claude on the next turn is exactly what is stored, tool calls included.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_message')]
#[ORM\UniqueConstraint(columns: ['conversation_id', 'position'])]
class ConversationMessageEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    /** Order in the thread: two messages can share the same second. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $position;

    #[ORM\Column(type: Types::STRING, enumType: MessageRole::class, length: 16)]
    private MessageRole $role;

    /** @var list<array<string,mixed>> */
    #[ORM\Column(type: Types::JSON)]
    private array $content;

    #[ORM\Column(type: Types::STRING, enumType: MessageStatus::class, length: 16)]
    private MessageStatus $status;

    #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
    private ?string $model = null;

    #[ORM\Column(name: 'input_tokens', type: Types::INTEGER)]
    private int $inputTokens = 0;

    #[ORM\Column(name: 'output_tokens', type: Types::INTEGER)]
    private int $outputTokens = 0;

    /** The thumb of the creator on an answer: up, down, or none. */
    #[ORM\Column(type: Types::STRING, length: 8, nullable: true)]
    private ?string $feedback = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /** When the answer, its tools included, was over: what the thread says it took. */
    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $finishedAt = null;

    /** @param list<array<string,mixed>> $content */
    public function __construct(
        ConversationEntity $conversation,
        int $position,
        MessageRole $role,
        array $content,
        MessageStatus $status = MessageStatus::COMPLETE,
    ) {
        $this->id = new Id();
        $this->workspace = $conversation->getWorkspace();
        $this->conversation = $conversation;
        $this->position = $position;
        $this->role = $role;
        $this->content = $content;
        $this->status = $status;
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

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getRole(): MessageRole
    {
        return $this->role;
    }

    /** @return list<array<string,mixed>> */
    public function getContent(): array
    {
        return $this->content;
    }

    public function getStatus(): MessageStatus
    {
        return $this->status;
    }

    /** Only tool results: Claude needs them, the thread does not show them. */
    public function isToolResults(): bool
    {
        return $this->role === MessageRole::USER
            && $this->content !== []
            && array_all($this->content, static fn(array $block): bool => ($block['type'] ?? '') === 'tool_result');
    }

    /** @param list<array<string,mixed>> $content */
    public function finish(array $content, MessageStatus $status, string $model, int $inputTokens, int $outputTokens): void
    {
        $this->content = $content;
        $this->status = $status;
        $this->model = $model;
        $this->inputTokens = $inputTokens;
        $this->outputTokens = $outputTokens;
        $this->ended();
    }

    public function ended(): void
    {
        $this->finishedAt = new DateTimeImmutable();
    }

    /** The seconds it took, or null when it is not known. */
    public function getDuration(): ?int
    {
        return $this->finishedAt === null ? null : max(0, $this->finishedAt->getTimestamp() - $this->createdAt->getTimestamp());
    }

    /** @param list<array<string,mixed>> $content */
    public function rewrite(array $content): void
    {
        $this->content = $content;
    }

    /** Said in the voice mode, by GPT-Live (or Realtime before it): not Claude, and not a note. */
    public function isSpoken(): bool
    {
        return str_starts_with((string) $this->model, 'gpt-live') || str_starts_with((string) $this->model, 'gpt-realtime');
    }

    /**
     * The tokens of a spoken answer are declared by the browser, which read
     * them in the `response.completed` of the brain: the platform never sees that stream.
     */
    public function isUsageDeclared(): bool
    {
        return $this->isSpoken();
    }

    public function markStatus(MessageStatus $status): void
    {
        $this->status = $status;
    }

    public function getFeedback(): ?string
    {
        return $this->feedback;
    }

    public function rate(?string $feedback): void
    {
        $this->feedback = in_array($feedback, ['up', 'down'], true) ? $feedback : null;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the thread showed, in order: text as Claude writes it, tool calls,
 * the end of a turn. The answer is written here as it comes, so a tab that
 * closes loses nothing and a tab that comes back reads on from `seq`.
 *
 * Written and read by SQL only (ConversationEvents): mapped for the schema.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_event')]
#[ORM\Index(columns: ['conversation_id', 'seq'])]
class ConversationEventEntity implements WorkspaceScoped
{
    // MySQL numbers the events (AUTO_INCREMENT): PHP never writes seq.
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
    private string $seq; // @phpstan-ignore property.onlyRead

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $type;

    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $data;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /** @param array<string,mixed> $data The ORM way; ConversationEvents writes the same row by SQL. */
    public function __construct(ConversationEntity $conversation, string $type, array $data = [])
    {
        $this->workspace = $conversation->getWorkspace();
        $this->conversation = $conversation;
        $this->type = $type;
        $this->data = $data;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getSeq(): int
    {
        return (int) $this->seq;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getConversation(): ConversationEntity
    {
        return $this->conversation;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /** @return array<string,mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

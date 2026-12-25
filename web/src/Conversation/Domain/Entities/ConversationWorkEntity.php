<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use Conversation\Domain\ValueObjects\WorkStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One work of the agent: from what was asked of it to the answer that ends it, its clicks, pauses and restarts
 * included. It outlives the process that runs it: all that is needed to go on is in the database.
 *
 * Written by SQL only (ConversationWorks), several processes at once: mapped for the schema and for the queries.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_work')]
#[ORM\UniqueConstraint(columns: ['conversation_id', 'is_open'])]
#[ORM\Index(columns: ['status', 'available_at'])]
#[ORM\Index(columns: ['notify_at'])]
class ConversationWorkEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    /** The agent acts with the rights of this person, never more. */
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    /** What started it: message, decision, regenerate, resume, job, schedule. */
    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $origin;

    /** The last message there was when it began: the actions left undone before it are not its own. */
    #[ORM\Column(name: 'start_position', type: Types::INTEGER, options: ['default' => 0])]
    private int $startPosition = 0;

    #[ORM\Column(type: Types::STRING, enumType: WorkStatus::class, length: 16)]
    private WorkStatus $status = WorkStatus::QUEUED;

    /** True, or empty once over: the unique index allows one open work per thread. */
    #[ORM\Column(name: 'is_open', type: Types::BOOLEAN, nullable: true)]
    private ?bool $open = true;

    /** What the creator asked of the process that runs it, wherever it is: `stop`, `pause`, or `next` (stop, and read what I wrote). */
    #[ORM\Column(type: Types::STRING, length: 8, nullable: true)]
    private ?string $asked = null;

    /** Something was added to the thread since the process last looked: it is not over. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $woken = false;

    /** Times a process took it since it last moved forward: a work that kills its process is not taken for ever. */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $attempts = 0;

    /** Answers of the model so far. */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $rounds = 0;

    #[ORM\Column(name: 'credits_spent', type: Types::FLOAT, options: ['default' => 0])]
    private float $creditsSpent = 0.0;

    /** Past it, the agent waits for a sign of its creator, which raises it (ConversationWorks::wake). Empty for a helper: the work it is a part of has one. */
    #[ORM\Column(name: 'credits_limit', type: Types::FLOAT, nullable: true)]
    private ?float $creditsLimit = null;

    /** Before this moment, the request that asked for it is about to run it itself. */
    #[ORM\Column(name: 'available_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $availableAt;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $finishedAt = null;

    /** The creator is told of what it came to at this moment, unless they have seen it before. */
    #[ORM\Column(name: 'notify_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $notifyAt = null;

    /** The ORM way; ConversationWorks writes the same row by SQL. */
    public function __construct(ConversationEntity $conversation, UserEntity $user, string $origin)
    {
        $this->id = new Id();
        $this->workspace = $conversation->getWorkspace();
        $this->conversation = $conversation;
        $this->user = $user;
        $this->origin = $origin;
        $this->createdAt = new DateTimeImmutable();
        $this->availableAt = $this->createdAt;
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

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getStatus(): WorkStatus
    {
        return $this->status;
    }
}

<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the creator asked the agent to say or to do later in a thread, once or again and again (Schedules). Over, it is
 * deleted: the thread keeps what it said.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_schedule')]
#[ORM\Index(columns: ['next_at'])]
class ConversationScheduleEntity implements WorkspaceScoped
{
    /** Told to the creator as it is. */
    public const REMINDER = 'reminder';
    /** Wakes the agent, which does it. */
    public const TASK = 'task';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $kind;

    #[ORM\Column(type: Types::TEXT)]
    private string $text;

    /** @var array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string} When, at the hour of the creator (Schedules::next). */
    #[ORM\Column(type: Types::JSON)]
    private array $rule;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $timezone;

    #[ORM\Column(name: 'next_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $nextAt;

    public function __construct(ConversationEntity $conversation, UserEntity $user)
    {
        $this->id = new Id();
        $this->workspace = $conversation->getWorkspace();
        $this->conversation = $conversation;
        $this->user = $user;
    }

    /** @param array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string} $rule */
    public function plan(string $kind, string $text, array $rule, string $timezone, DateTimeImmutable $next): void
    {
        $this->kind = $kind;
        $this->text = $text;
        $this->rule = $rule;
        $this->timezone = $timezone;
        $this->nextAt = $next->setTimezone(new DateTimeZone('UTC'));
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

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getText(): string
    {
        return $this->text;
    }

    /** @return array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string} */
    public function getRule(): array
    {
        return $this->rule;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getNextAt(): DateTimeInterface
    {
        return $this->nextAt;
    }
}

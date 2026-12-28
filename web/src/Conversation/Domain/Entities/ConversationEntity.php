<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use Agent\Domain\Entities\TrainingRequestEntity;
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
 * The thread of one creator, in one company. Nobody else reads it, not even
 * an owner of the company: it holds what the creator thinks aloud.
 *
 * `trainingRequest` is for the thread a request may have of its own (brief),
 * not built yet: the main thread leaves it empty.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation')]
#[ORM\Index(columns: ['workspace_id', 'owner_id', 'updated_at'])]
class ConversationEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'owner_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $owner;

    #[ORM\ManyToOne(targetEntity: TrainingRequestEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_id', nullable: true, onDelete: 'SET NULL')]
    private ?TrainingRequestEntity $trainingRequest = null;

    #[ORM\Column(type: Types::STRING, length: 200)]
    private string $title;

    /** The folder of the creator the thread is sorted in, if any. */
    #[ORM\ManyToOne(targetEntity: ConversationFolderEntity::class)]
    #[ORM\JoinColumn(name: 'folder_id', nullable: true, onDelete: 'SET NULL')]
    private ?ConversationFolderEntity $folder = null;

    /** The key of the model the creator chose, among those of his plan (AiModels). Empty: the default. */
    #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
    private ?string $model = null;

    /** The effort the creator chose for that model. Empty: the default of the model. */
    #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
    private ?string $effort = null;

    /** Selected creation mode (tutorial | capsule | webinar), or null for automatic routing (Lot 10). */
    #[ORM\Column(name: 'creation_mode', type: Types::STRING, length: 16, nullable: true)]
    private ?string $creationMode = null;

    /** Lot 12, PR 12.3: Selected execution target for tutorials (`workstation` | `cloud`). */
    #[ORM\Column(name: 'execution_target', type: Types::STRING, length: 16, options: ['default' => 'workstation'])]
    private string $executionTarget = 'workstation';

    /** Selected video aspect ratio (16:9 | 1:1 | 9:16), or null for automatic. */
    #[ORM\Column(name: 'aspect_ratio', type: Types::STRING, length: 12, nullable: true)]
    private ?string $aspectRatio = null;

    /** Selected target video duration in seconds (5..600), or null for automatic. */
    #[ORM\Column(name: 'target_duration_s', type: Types::INTEGER, nullable: true)]
    private ?int $targetDurationS = null;

    /** The quality of the films asked here, which decides who makes them and at what price. */
    #[ORM\Column(name: 'film_quality', type: Types::STRING, length: 12, options: ['default' => 'standard'])]
    private string $filmQuality = 'standard';

    /** Where the creator was when they last wrote, as their browser says it. Null: not known. */
    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    private ?string $timezone = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    /** Pinned threads come first in the sidebar. */
    #[ORM\Column(name: 'pinned_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $pinnedAt = null;

    /** A title given by the creator is kept: the generated one only replaces the first words. */
    #[ORM\Column(name: 'title_by_user', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $titleByUser = false;

    /** The sandbox of the agent in this thread, at the provider: its files stay there from one message to the next. */
    #[ORM\Column(name: 'container_id', type: Types::STRING, length: 128, nullable: true)]
    private ?string $containerId = null;

    /** The page the agent has open in the isolated browser, for this thread. */
    #[ORM\Column(name: 'browser_session', type: Types::STRING, length: 64, nullable: true)]
    private ?string $browserSession = null;

    /** The call that gave this thread its work: it is the one of an agent helping another one, nobody writes in it. */
    #[ORM\ManyToOne(targetEntity: ConversationToolCallEntity::class)]
    #[ORM\JoinColumn(name: 'delegated_by_id', nullable: true, onDelete: 'CASCADE')]
    private ?ConversationToolCallEntity $delegatedBy = null;

    /** The thread the agent opened this one from, as long as it waits to be told what came of it. */
    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'opened_from_id', nullable: true, onDelete: 'SET NULL')]
    private ?ConversationEntity $openedFrom = null;

    public function __construct(WorkspaceEntity $workspace, UserEntity $owner, string $title = '')
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->owner = $owner;
        $this->title = mb_substr(trim($title), 0, 200);
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    /** Empty for the main thread of the creator. */
    public function getTrainingRequest(): ?TrainingRequestEntity
    {
        return $this->trainingRequest;
    }

    /** The request asked from this thread: one per thread, so the tools always know which one. */
    public function attach(TrainingRequestEntity $request): void
    {
        $this->trainingRequest = $request;
    }

    public function getOwner(): UserEntity
    {
        return $this->owner;
    }

    public function isOwnedBy(UserEntity $user): bool
    {
        return (string) $this->owner->getId() === (string) $user->getId();
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    /** The first words of the creator name a thread that has no title yet. */
    public function nameAfter(string $text): void
    {
        if ($this->title === '') {
            $words = trim((string) preg_replace('/\s+/u', ' ', $text));
            // Never in the middle of a word: the last whole one, then « … ».
            $this->title = mb_strlen($words) <= 80
                ? $words
                : rtrim(mb_substr((string) preg_replace('/\s+\S*$/u', '', mb_substr($words, 0, 81)), 0, 80), ' ,;:.') . '…';
        }
    }

    public function getFolder(): ?ConversationFolderEntity
    {
        return $this->folder;
    }

    public function moveTo(?ConversationFolderEntity $folder): void
    {
        $this->folder = $folder;
    }

    /** A title the creator gives: it replaces the first words, and no generated title replaces it. */
    public function rename(string $title): void
    {
        $this->title = mb_substr(trim($title), 0, 200);
        $this->titleByUser = true;
    }

    public function isNamed(): bool
    {
        return $this->titleByUser;
    }

    /** The few words Claude found, unless the creator named the thread. */
    public function entitle(string $title): bool
    {
        $title = trim(mb_substr((string) preg_replace('/^[\s"«».]+|[\s"«».]+$/u', '', $title), 0, 80));
        if ($this->titleByUser || $title === '') {
            return false;
        }
        $this->title = $title;

        return true;
    }

    public function pin(bool $pinned): void
    {
        $this->pinnedAt = $pinned ? new DateTimeImmutable() : null;
    }

    public function getPinnedAt(): ?DateTimeInterface
    {
        return $this->pinnedAt;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function useModel(?string $model): void
    {
        $this->model = $model;
    }

    public function getEffort(): ?string
    {
        return $this->effort;
    }

    public function useEffort(?string $effort): void
    {
        $this->effort = $effort;
    }

    public function getCreationMode(): ?string
    {
        return $this->creationMode;
    }

    public function useCreationMode(?string $mode): void
    {
        $clean = is_string($mode) ? strtolower(trim($mode)) : null;
        $this->creationMode = in_array($clean, ['tutorial', 'capsule', 'webinar', 'course'], true) ? $clean : null;
    }

    public function getExecutionTarget(): string
    {
        return $this->executionTarget;
    }

    public function useExecutionTarget(?string $target): void
    {
        $clean = is_string($target) ? strtolower(trim($target)) : null;
        $this->executionTarget = in_array($clean, ['workstation', 'cloud'], true) ? $clean : 'workstation';
    }

    public function getAspectRatio(): ?string
    {
        return $this->aspectRatio;
    }

    public function useAspectRatio(?string $ratio): void
    {
        $clean = is_string($ratio) ? trim($ratio) : null;
        $this->aspectRatio = in_array($clean, ['16:9', '1:1', '9:16'], true) ? $clean : null;
    }

    public function getTargetDurationS(): ?int
    {
        return $this->targetDurationS;
    }

    public function useTargetDurationS(?int $seconds): void
    {
        if ($seconds === null || $seconds <= 0) {
            $this->targetDurationS = null;
            return;
        }
        $this->targetDurationS = max(5, min(600, $seconds));
    }

    public function getFilmQuality(): string
    {
        return $this->filmQuality;
    }

    public function useFilmQuality(string $quality): void
    {
        $this->filmQuality = $quality === 'advanced' ? 'advanced' : 'standard';
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    /** Said by the browser at each message: a name PHP does not know changes nothing. */
    public function useTimezone(mixed $timezone): void
    {
        if (is_string($timezone) && in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            $this->timezone = $timezone;
        }
    }

    public function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    /**
     * The provider keeps an idle sandbox for thirty days and wakes it up when it is asked for: the date it gives is only
     * the one of its next pause. One that is really gone is refused, and forgotten then.
     */
    public function getContainerId(): ?string
    {
        return $this->containerId;
    }

    public function rememberContainer(string $containerId): void
    {
        $clean = trim($containerId);
        if ($clean !== '' && strlen($clean) <= 128) {
            $this->containerId = $clean;
        }
    }

    public function clearContainer(): void
    {
        $this->containerId = null;
    }

    public function getBrowserSession(): ?string
    {
        return $this->browserSession;
    }

    public function browseWith(?string $session): void
    {
        $this->browserSession = $session;
    }

    /** Another thread of the same creator, for a part of what they ask here: sorted with this one, and set the same way. */
    public function open(string $title): self
    {
        $opened = new self($this->workspace, $this->owner);
        $opened->rename($title);
        $opened->openedFrom = $this;
        foreach (['folder', 'model', 'effort', 'executionTarget', 'aspectRatio', 'targetDurationS', 'filmQuality', 'timezone'] as $choice) {
            $opened->{$choice} = $this->{$choice};
        }

        return $opened;
    }

    public function getOpenedFrom(): ?self
    {
        return $this->openedFrom;
    }

    /** What came of this one is told in the thread it was opened from. */
    public function handedBack(): void
    {
        $this->openedFrom = null;
    }

    /** The thread of an agent that helps: its work was given by a call of another thread. */
    public function delegateFrom(ConversationToolCallEntity $call): void
    {
        $this->delegatedBy = $call;
    }

    public function getDelegatedBy(): ?ConversationToolCallEntity
    {
        return $this->delegatedBy;
    }

    /** Where what the agent makes belongs: the thread of the creator, even when a helper makes it. */
    public function home(): self
    {
        return $this->delegatedBy?->getConversation() ?? $this;
    }
}

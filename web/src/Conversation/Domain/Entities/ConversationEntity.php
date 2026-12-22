<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use Agent\Domain\Entities\TrainingRequestEntity;
use DateTimeImmutable;
use DateTimeInterface;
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

    /** The stop button of the composer: the turn reads it while Claude writes. Written by SQL only. */
    #[ORM\Column(name: 'stop_requested_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $stopRequestedAt = null;

    /** Set while Claude answers: one turn at a time. Written by SQL only, see ConversationTurns. */
    #[ORM\Column(name: 'turn_started_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $turnStartedAt = null;

    /** Anthropic `code_execution` sandbox container reused across tool rounds and follow-ups. */
    #[ORM\Column(name: 'container_id', type: Types::STRING, length: 128, nullable: true)]
    private ?string $containerId = null;

    #[ORM\Column(name: 'container_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $containerExpiresAt = null;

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

    public function getStopRequestedAt(): ?DateTimeInterface
    {
        return $this->stopRequestedAt;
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

    public function getTurnStartedAt(): ?DateTimeInterface
    {
        return $this->turnStartedAt;
    }

    /** Returns the active Anthropic code_execution container id if still valid (30s safety margin). */
    public function getActiveContainerId(?DateTimeImmutable $now = null): ?string
    {
        if ($this->containerId === null || $this->containerId === '') {
            return null;
        }
        $now ??= new DateTimeImmutable();
        if ($this->containerExpiresAt !== null && $this->containerExpiresAt <= $now->modify('+30 seconds')) {
            return null;
        }

        return $this->containerId;
    }

    public function rememberContainer(string $containerId, ?DateTimeImmutable $expiresAt = null): void
    {
        $clean = trim($containerId);
        if ($clean === '' || strlen($clean) > 128) {
            return;
        }
        $this->containerId = $clean;
        $this->containerExpiresAt = $expiresAt;
    }

    public function clearContainer(): void
    {
        $this->containerId = null;
        $this->containerExpiresAt = null;
    }
}

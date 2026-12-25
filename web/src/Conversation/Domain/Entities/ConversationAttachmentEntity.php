<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use File\Domain\Entities\FileEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A file of a thread: dropped by the creator, or made by the agent in its sandbox (`producedAs`). Any format is kept;
 * `kind` says how Claude reads it, and `text` keeps what was read once (an Office document's
 * text, an audio or video transcript) so it is not read again at each turn.
 *
 * The bytes are a FileEntity in private storage: the erasure of a company
 * removes them with the rest of its files.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_attachment')]
class ConversationAttachmentEntity implements WorkspaceScoped
{
    public const KINDS = ['image', 'pdf', 'text', 'office', 'audio', 'video', 'video_link', 'other'];

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    /** The message that sent it, or the answer that made it; empty while it waits in the composer. */
    #[ORM\ManyToOne(targetEntity: ConversationMessageEntity::class)]
    #[ORM\JoinColumn(name: 'message_id', nullable: true, onDelete: 'CASCADE')]
    private ?ConversationMessageEntity $message = null;

    #[ORM\ManyToOne(targetEntity: FileEntity::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private FileEntity $file;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $name;

    #[ORM\Column(name: 'media_type', type: Types::STRING, length: 127)]
    private string $mediaType;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $kind;

    #[ORM\Column(type: Types::BIGINT)]
    private string $size;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $text = null;

    /** The copy the provider keeps for a while, for its sandbox and its models. */
    #[ORM\Column(name: 'provider_file_id', type: Types::STRING, length: 128, nullable: true)]
    private ?string $providerFileId = null;

    #[ORM\Column(name: 'provider_file_until', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $providerFileUntil = null;

    /**
     * Not from the creator. Made by the agent: the id its sandbox gave it, as the answer names it. Or a copy, for the
     * sandbox, of something kept elsewhere: `copy:` and what it holds.
     */
    #[ORM\Column(name: 'produced_as', type: Types::STRING, length: 128, nullable: true)]
    private ?string $producedAs = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(
        ConversationEntity $conversation,
        FileEntity $file,
        string $name,
        string $mediaType,
        string $kind,
        int $size,
    ) {
        $this->id = new Id();
        $this->conversation = $conversation;
        $this->workspace = $conversation->getWorkspace();
        $this->file = $file;
        $this->name = mb_substr($name, 0, 255);
        $this->mediaType = mb_substr($mediaType, 0, 127);
        $this->kind = in_array($kind, self::KINDS, true) ? $kind : 'other';
        $this->size = (string) $size;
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

    public function getMessage(): ?ConversationMessageEntity
    {
        return $this->message;
    }

    public function attachTo(ConversationMessageEntity $message): void
    {
        $this->message = $message;
    }

    public function getFile(): FileEntity
    {
        return $this->file;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getMediaType(): string
    {
        return $this->mediaType;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getSize(): int
    {
        return (int) $this->size;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function keepText(string $text): void
    {
        $this->text = $text;
    }

    /** The copy at the provider, when it is there for a day more at least. */
    public function getProviderFileId(): ?string
    {
        return $this->providerFileUntil > new DateTimeImmutable('+1 day') ? $this->providerFileId : null;
    }

    public function copiedAs(string $providerFileId, DateTimeInterface $until): void
    {
        $this->providerFileId = $providerFileId;
        $this->providerFileUntil = $until;
    }

    public function forgetCopy(): void
    {
        $this->providerFileId = $this->providerFileUntil = null;
    }

    public function getProducedAs(): ?string
    {
        return $this->producedAs;
    }

    /** Only there for the agent: « copy: », what its sandbox needs of something kept elsewhere; « check: », what it looked at, or a draft. */
    public function isInternal(): bool
    {
        return str_contains((string) $this->producedAs, ':');
    }

    public function producedAs(string $fileId): void
    {
        $this->producedAs = $fileId;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

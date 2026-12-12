<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A document of a thread, shown in the canvas: written by Claude, or taken
 * from one of its answers, then edited by the creator. Each save is a
 * version; the scenario of the request is not one of these, its document is
 * read from the scenario itself.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_document')]
class ConversationDocumentEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $title;

    /** How it is shown: a page, or slides (one per `---` or level-1 heading). */
    public const LAYOUTS = ['document', 'slides'];

    #[ORM\Column(type: Types::STRING, length: 16, options: ['default' => 'document'])]
    private string $layout = 'document';

    /** The number of its latest version. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(ConversationEntity $conversation, string $title)
    {
        $this->id = new Id();
        $this->conversation = $conversation;
        $this->workspace = $conversation->getWorkspace();
        $this->title = self::clean($title);
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public static function clean(string $title): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');

        return mb_substr($title !== '' ? $title : 'Document', 0, 255);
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

    public function getTitle(): string
    {
        return $this->title;
    }

    public function entitle(string $title): void
    {
        $this->title = self::clean($title);
    }

    public function getLayout(): string
    {
        return $this->layout;
    }

    public function lay(string $layout): void
    {
        if (!in_array($layout, self::LAYOUTS, true)) {
            throw new \InvalidArgumentException('Mise en page inconnue : ' . $layout);
        }
        $this->layout = $layout;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /** The number the next version takes. */
    public function nextVersion(): int
    {
        $this->version++;
        $this->updatedAt = new DateTimeImmutable();

        return $this->version;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }
}

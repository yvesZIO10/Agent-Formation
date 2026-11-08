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

/** One version of a document of a thread, in Markdown: never changed once written. */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_document_version')]
#[ORM\UniqueConstraint(columns: ['document_id', 'number'])]
class ConversationDocumentVersionEntity implements WorkspaceScoped
{
    public const SOURCE_ASSISTANT = 'assistant';
    public const SOURCE_EDITOR = 'editor';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationDocumentEntity::class)]
    #[ORM\JoinColumn(name: 'document_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationDocumentEntity $document;

    #[ORM\Column(type: Types::INTEGER)]
    private int $number;

    #[ORM\Column(type: Types::TEXT)]
    private string $content;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $source;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(ConversationDocumentEntity $document, string $content, string $source)
    {
        $this->id = new Id();
        $this->document = $document;
        $this->workspace = $document->getWorkspace();
        $this->number = $document->nextVersion();
        $this->content = $content;
        $this->source = $source === self::SOURCE_EDITOR ? self::SOURCE_EDITOR : self::SOURCE_ASSISTANT;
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

    public function getDocument(): ConversationDocumentEntity
    {
        return $this->document;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}

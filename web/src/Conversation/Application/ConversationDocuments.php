<?php

declare(strict_types=1);

namespace Conversation\Application;

use Assistant\Application\SlideDeck;
use Conversation\Domain\Entities\ConversationDocumentEntity;
use Conversation\Domain\Entities\ConversationDocumentVersionEntity;
use Conversation\Domain\Entities\ConversationEntity;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;

/**
 * The documents of a thread: what Claude writes for the creator, shown in the
 * canvas, edited there. A save is a new version, and a save from a version
 * that is no longer the latest is refused: nothing written meanwhile is lost.
 */
class ConversationDocuments
{
    /** Markdown, in bytes: a long document, not a book. */
    public const MAX_BYTES = 100_000;
    /** With the design of its slides, which is much heavier than their text. */
    private const MAX_DESIGNED_BYTES = 512 * 1024;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function create(ConversationEntity $conversation, string $title, string $content, string $source, string $layout = 'document'): ConversationDocumentVersionEntity
    {
        $content = self::content($content);
        $document = new ConversationDocumentEntity($conversation, $title);
        $document->lay($layout);
        $version = new ConversationDocumentVersionEntity($document, $content, $source);
        $this->em->persist($document);
        $this->em->persist($version);
        $this->em->flush();

        return $version;
    }

    /** @throws DocumentChanged when `base` is not the latest version any more */
    public function write(ConversationDocumentEntity $document, string $content, string $source, ?int $base = null, ?string $title = null): ConversationDocumentVersionEntity
    {
        $content = self::content($content);
        if ($base !== null && $base !== $document->getVersion()) {
            throw new DocumentChanged($document->getVersion());
        }
        if ($title !== null && trim($title) !== '') {
            $document->entitle($title);
        }
        $version = new ConversationDocumentVersionEntity($document, $content, $source);
        $this->em->persist($version);
        $this->em->flush();

        return $version;
    }

    /** Shown as a page or as slides: the content and its versions do not change. */
    public function lay(ConversationDocumentEntity $document, string $layout): void
    {
        $document->lay($layout);
        $this->em->flush();
    }

    /** A document of this thread, or null: an id of another thread or company finds nothing. */
    public function find(ConversationEntity $conversation, string $id): ?ConversationDocumentEntity
    {
        if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return null;
        }
        $document = $this->em->find(ConversationDocumentEntity::class, new Id($id));

        return $document instanceof ConversationDocumentEntity
            && (string) $document->getConversation()->getId() === (string) $conversation->getId()
            ? $document
            : null;
    }

    /** @return list<ConversationDocumentEntity> */
    public function of(ConversationEntity $conversation): array
    {
        return $this->em->getRepository(ConversationDocumentEntity::class)->findBy(['conversation' => $conversation], ['createdAt' => 'ASC']);
    }

    public function version(ConversationDocumentEntity $document, ?int $number = null): ?ConversationDocumentVersionEntity
    {
        return $this->em->getRepository(ConversationDocumentVersionEntity::class)->findOneBy([
            'document' => $document,
            'number' => $number ?? $document->getVersion(),
        ]);
    }

    /** @return list<ConversationDocumentVersionEntity> */
    public function versions(ConversationDocumentEntity $document): array
    {
        return $this->em->getRepository(ConversationDocumentVersionEntity::class)->findBy(['document' => $document], ['number' => 'ASC']);
    }

    /** Permanently deletes a document and all of its versions from the thread. */
    public function delete(ConversationDocumentEntity $document): void
    {
        $this->em->remove($document);
        $this->em->flush();
    }

    /** @return array<string,mixed> */
    public static function view(ConversationDocumentVersionEntity $version, bool $withContent = true): array
    {
        $document = $version->getDocument();

        return [
            'id' => (string) $document->getId(),
            'title' => $document->getTitle(),
            'format' => 'markdown',
            'layout' => $document->getLayout(),
            'version' => $version->getNumber(),
            'latest' => $document->getVersion(),
            'source' => $version->getSource(),
            'size' => strlen($version->getContent()),
            'created_at' => $version->getCreatedAt()->format(DateTimeInterface::ATOM),
        ] + ($withContent ? ['content' => $version->getContent()] : []);
    }

    private static function content(string $content): string
    {
        $content = str_replace("\r\n", "\n", $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new InvalidArgumentException('Le document doit être du texte UTF-8.');
        }
        [$text, $deck] = SlideDeck::split($content);
        if (strlen($text) > self::MAX_BYTES || strlen($content) > self::MAX_DESIGNED_BYTES) {
            throw new InvalidArgumentException('Le document dépasse ' . (self::MAX_BYTES / 1000) . ' Ko.');
        }

        // An unreadable design is not kept: the slides are drawn from the text.
        return $deck === null || SlideDeck::isValid($deck) ? $content : $text;
    }
}

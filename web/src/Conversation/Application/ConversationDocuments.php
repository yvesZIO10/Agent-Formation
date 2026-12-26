<?php

declare(strict_types=1);

namespace Conversation\Application;

use Assistant\Application\SlideDeck;
use Conversation\Domain\Entities\ConversationDocumentEntity;
use Conversation\Domain\Entities\ConversationDocumentVersionEntity;
use Conversation\Domain\Entities\ConversationEntity;
use DateTimeInterface;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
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
        $this->ownPictures($content, $source);
        $document = new ConversationDocumentEntity($conversation, $title);
        $document->lay($layout);
        $version = new ConversationDocumentVersionEntity($document, $content, $source);
        $this->em->persist($document);
        $this->em->persist($version);
        $this->em->flush();

        return $version;
    }

    /** @throws DocumentChanged when `base` is not the latest version any more */
    public function write(ConversationDocumentEntity $document, string $content, string $source, ?int $base = null, ?string $title = null, ?string $layout = null): ConversationDocumentVersionEntity
    {
        $content = self::content($content);

        return $this->em->getConnection()->transactional(function () use ($document, $content, $source, $base, $title, $layout): ConversationDocumentVersionEntity {
            // The creator and the agent may save at the same moment: the second one sees the version of the first.
            $this->em->refresh($document, LockMode::PESSIMISTIC_WRITE);
            if ($base !== null && $base !== $document->getVersion()) {
                throw new DocumentChanged($document->getVersion());
            }
            $this->ownPictures($content, $source, $document);
            if ($title !== null && trim($title) !== '') {
                $document->entitle($title);
            }
            if ($layout !== null) {
                $document->lay($layout);
            }
            $version = new ConversationDocumentVersionEntity($document, $content, $source);
            $this->em->persist($version);
            $this->em->flush();

            return $version;
        });
    }

    /** Shown as a page or as slides: the content and its versions do not change. */
    public function lay(ConversationDocumentEntity $document, string $layout): void
    {
        $document->lay($layout);
        $this->em->flush();
    }

    /**
     * A document of the creator of this thread, in this company: written here or in another of their threads, so « la
     * fiche de la semaine dernière » can be read and corrected from any of them. Null for anything else.
     */
    public function find(ConversationEntity $conversation, string $id): ?ConversationDocumentEntity
    {
        if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return null;
        }
        $document = $this->em->find(ConversationDocumentEntity::class, new Id($id));
        $home = $document instanceof ConversationDocumentEntity ? $document->getConversation() : null;

        return $home !== null
            && $home->isOwnedBy($conversation->getOwner())
            && (string) $home->getWorkspace()->getId() === (string) $conversation->getWorkspace()->getId()
            ? $document
            : null;
    }

    /** The same for the tools of the agent, which take a file for a document at times. */
    public function get(ConversationEntity $conversation, string $id): ConversationDocumentEntity
    {
        return $this->find($conversation, $id) ?? throw new RuntimeException(
            "Aucun document du canevas n'a l'id {$id}. S'il s'agit d'un fichier (Word, Excel, PDF, image…), il s'ouvre dans ton bac à sable avec open_in_sandbox.",
        );
    }

    /** @return list<ConversationDocumentEntity> */
    public function of(ConversationEntity $conversation): array
    {
        return $this->em->getRepository(ConversationDocumentEntity::class)->findBy(['conversation' => $conversation], ['createdAt' => 'ASC']);
    }

    /** @return list<ConversationDocumentEntity> The latest documents of the other threads of the same creator. */
    public function elsewhere(ConversationEntity $conversation, int $most = 20): array
    {
        return $this->em->createQuery(
            'SELECT d, c FROM ' . ConversationDocumentEntity::class . ' d JOIN d.conversation c'
            . ' WHERE c.workspace = :workspace AND c.owner = :owner AND c <> :here ORDER BY d.updatedAt DESC',
        )
            ->setParameter('workspace', $conversation->getWorkspace()->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('owner', $conversation->getOwner()->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('here', $conversation->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setMaxResults($most)->getResult();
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

    /**
     * What the agent writes shows no picture of another site: the browser of its creator would call it, with whatever a
     * booby-trapped page had put in the address. The ones the creator placed stay.
     */
    private function ownPictures(string $content, string $source, ?ConversationDocumentEntity $document = null): void
    {
        $outside = $source === ConversationDocumentVersionEntity::SOURCE_ASSISTANT ? self::picturesFromOutside($content) : [];
        if ($outside !== [] && $document !== null) {
            $outside = array_diff($outside, ...array_map(static fn(ConversationDocumentVersionEntity $version): array => self::picturesFromOutside($version->getContent()), $this->versions($document)));
        }
        if ($outside !== []) {
            throw new InvalidArgumentException('une image vient de DemoBox, pas d\'un autre site. Récupère-la d\'abord avec tes outils (fetch_stock_media, use_knowledge_asset, capture_product_visual, generate_scene_images), ou laisse le créateur l\'ajouter dans le canevas.');
        }
    }

    /** @return list<string> */
    private static function picturesFromOutside(string $content): array
    {
        [$text, $deck] = SlideDeck::split($content);
        preg_match_all('/!\[[^\]]*\]\(\s*<?([^)]*)/', $text, $images);
        $found = $images[1];
        $drawn = $deck === null ? null : json_decode($deck, true);
        if (is_array($drawn)) {
            array_walk_recursive($drawn, static function (mixed $value, int|string $key) use (&$found): void {
                if ($key === 'src' && is_string($value)) {
                    $found[] = trim($value);
                }
            });
        }

        // A path of this site, or a picture carried in the document itself.
        return array_values(array_filter($found, static fn(string $src): bool => $src !== '' && preg_match('~^(/(?![/\\\\])|data:image/)~i', $src) !== 1));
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

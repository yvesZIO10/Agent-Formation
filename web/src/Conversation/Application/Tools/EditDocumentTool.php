<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Assistant\Application\SlideDeck;
use Conversation\Application\ConversationDocuments;
use Conversation\Application\ConversationTool;
use Conversation\Application\DocumentChanged;
use Conversation\Domain\Entities\ConversationDocumentVersionEntity;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * « Remplace mardi par jeudi »: a document corrected by exact replacements, everything else as it was, or taken back to
 * an older version. Each time a new version, and nothing at all when one of the replacements does not fit.
 */
final class EditDocumentTool implements ConversationTool
{
    public function __construct(private ConversationDocuments $documents)
    {
    }

    public function name(): string
    {
        return 'edit_document';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Corrige un document existant par remplacements précis : le reste du texte ne bouge pas, une nouvelle version est créée et les anciennes restent. C'est la façon normale de corriger ou de compléter un document, même un seul mot. "
                . "Chaque old_text est recopié exactement du document (lis-le d'abord avec read_document si tu ne l'as pas sous les yeux) et n'y apparaît qu'une fois : ajoute du texte autour s'il le faut. Pour insérer, remplace la ligne voisine par elle-même suivie de l'ajout ; pour supprimer, new_text est vide. "
                . "Avec restore_version, revient au texte d'une ancienne version. Regroupe toutes les corrections dans un seul appel : si l'une ne s'applique pas, aucune n'est faite. "
                . 'Pour les diapositives d\'une présentation (ordre, ajout, thème, mise en page), utilise edit_presentation.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'document_id' => ['type' => 'string'],
                    'edits' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'old_text' => ['type' => 'string', 'description' => 'Le passage à remplacer, recopié exactement.'],
                                'new_text' => ['type' => 'string', 'description' => 'Ce qui le remplace.'],
                                'replace_all' => ['type' => 'boolean', 'description' => 'Remplace toutes les occurrences, par exemple pour un nom.'],
                            ],
                            'required' => ['old_text', 'new_text'],
                        ],
                    ],
                    'restore_version' => ['type' => 'integer', 'description' => "Le numéro d'une ancienne version à remettre en place, avant les remplacements s'il y en a."],
                    'title' => ['type' => 'string', 'description' => "Un nouveau titre, s'il change."],
                ],
                'required' => ['document_id'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$conversation->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut corriger ses documents.');
        }
        $id = is_string($input['document_id'] ?? null) ? trim($input['document_id']) : '';
        $document = $this->documents->get($conversation, $id);
        $latest = $this->documents->version($document) ?? throw new RuntimeException("Le créateur n'a pas de document {$id}.");
        $restored = is_numeric($input['restore_version'] ?? null) ? (int) $input['restore_version'] : null;
        $from = $restored === null ? $latest : $this->documents->version($document, $restored)
            ?? throw new RuntimeException("Ce document n'a pas de version {$restored} : la dernière est la {$latest->getNumber()}.");

        // The design of the slides is not text to correct: it follows the version it belongs to.
        [$text, $deck] = SlideDeck::split($from->getContent());
        $edits = array_values(array_filter(is_array($input['edits'] ?? null) ? $input['edits'] : [], is_array(...)));
        $corrected = self::apply($text, $edits);
        $title = is_string($input['title'] ?? null) && trim($input['title']) !== '' ? $input['title'] : null;
        $content = SlideDeck::join($corrected, $deck);
        if ($content === $latest->getContent() && $title === null) {
            throw new RuntimeException('Ces remplacements ne changent rien au document.');
        }
        try {
            $version = $this->documents->write($document, $content, ConversationDocumentVersionEntity::SOURCE_ASSISTANT, $latest->getNumber(), $title);
        } catch (InvalidArgumentException | DocumentChanged $refused) {
            throw new RuntimeException('Correction refusée : ' . $refused->getMessage(), previous: $refused);
        }

        return ConversationDocuments::view($version, withContent: false) + [
            'replacements' => count($edits),
            'restored' => $restored,
            // What its card shows, when no new words do.
            'excerpt' => $edits === [] ? mb_strimwidth($corrected, 0, 400, '…') : null,
            'next' => "Le document corrigé est ouvert dans le canevas, version {$version->getNumber()}. La version {$latest->getNumber()} reste disponible.",
        ];
    }

    /** @param list<array<mixed>> $edits */
    public static function apply(string $text, array $edits): string
    {
        foreach ($edits as $i => $edit) {
            $old = is_string($edit['old_text'] ?? null) ? str_replace("\r\n", "\n", $edit['old_text']) : '';
            $new = is_string($edit['new_text'] ?? null) ? str_replace("\r\n", "\n", $edit['new_text']) : '';
            $shown = '« ' . mb_strimwidth($old, 0, 80, '…') . ' »';
            $found = $old === '' ? 0 : substr_count($text, $old);
            if ($found === 0) {
                throw new RuntimeException('Aucune correction faite. Le passage ' . ($i + 1) . " {$shown} n'est pas dans le document : relis-le avec read_document, le créateur l'a peut-être modifié, et recopie le passage exactement.");
            }
            if ($found > 1 && ($edit['replace_all'] ?? false) !== true) {
                throw new RuntimeException('Aucune correction faite. Le passage ' . ($i + 1) . " {$shown} apparaît {$found} fois : ajoute du texte autour pour n'en viser qu'un, ou mets replace_all.");
            }
            $text = str_replace($old, $new, $text);
        }

        return $text;
    }
}

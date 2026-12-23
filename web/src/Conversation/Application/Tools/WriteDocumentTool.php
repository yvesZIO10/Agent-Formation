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
 * A document for the creator, in the canvas: a new one, or a new version of
 * one of the thread when `document_id` is given. Shown as it is written.
 */
final class WriteDocumentTool implements ConversationTool
{
    public function __construct(private ConversationDocuments $documents)
    {
    }

    public function name(): string
    {
        return 'write_document';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Écrit un document en Markdown dans le canevas, à droite du fil : plan, procédure, fiche, courriel, texte à relire. "
                . "Le créateur le lit, le modifie et l'enregistre. Pour corriger un document du fil, donne son document_id et le texte complet : une nouvelle version est créée. "
                . "Pour une présentation (diapositives 16:9), mets layout à « slides » : chaque diapositive commence par un titre « # » ou après une ligne « --- » ; peu de texte par diapositive, des listes courtes. "
                . "Pour changer une présentation déjà écrite (ordre, ajout, suppression, thème, mise en page, fonds, notes), utilise edit_presentation. "
                . "N'écris pas le document dans ta réponse : une phrase suffit pour dire ce qu'il contient. Le scénario de la demande ne passe pas par cet outil.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'Le titre, en quelques mots.'],
                    'content' => ['type' => 'string', 'description' => 'Le document complet, en Markdown.'],
                    'layout' => ['type' => 'string', 'enum' => ['document', 'slides'], 'description' => "« document » (une page, par défaut) ou « slides » (une présentation)."],
                    'document_id' => ['type' => 'string', 'description' => "L'identifiant d'un document du fil, pour en écrire une nouvelle version."],
                ],
                'required' => ['title', 'content'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$conversation->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut y écrire un document.');
        }
        $title = is_string($input['title'] ?? null) ? $input['title'] : '';
        $content = is_string($input['content'] ?? null) ? $input['content'] : '';
        $id = is_string($input['document_id'] ?? null) ? trim($input['document_id']) : '';
        $layout = in_array($input['layout'] ?? null, ['document', 'slides'], true) ? $input['layout'] : null;

        try {
            if ($id === '') {
                $version = $this->documents->create($conversation, $title, $content, ConversationDocumentVersionEntity::SOURCE_ASSISTANT, $layout ?? 'document');
            } else {
                $document = $this->documents->find($conversation, $id)
                    ?? throw new RuntimeException("Ce fil n'a pas de document {$id}.");
                // The design of its slides stays: the assistant writes the text alone.
                $content = SlideDeck::join(SlideDeck::split($content)[0], SlideDeck::split((string) $this->documents->version($document)?->getContent())[1]);
                if ($layout !== null) {
                    $document->lay($layout);
                }
                $version = $this->documents->write($document, $content, ConversationDocumentVersionEntity::SOURCE_ASSISTANT, title: $title);
            }
        } catch (InvalidArgumentException | DocumentChanged $refused) {
            throw new RuntimeException('Document refusé : ' . $refused->getMessage(), previous: $refused);
        }

        return ConversationDocuments::view($version, withContent: false) + [
            'next' => "Le document est ouvert dans le canevas, version {$version->getNumber()}.",
        ];
    }
}

<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Assistant\Application\SlideDeck;
use Assistant\Application\SlideEdits;
use Conversation\Application\ConversationDocuments;
use Conversation\Application\ConversationTool;
use Conversation\Application\DocumentChanged;
use Conversation\Domain\Entities\ConversationDocumentVersionEntity;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/** « Mets la diapositive 4 en premier, sur fond sombre » : the slides of a presentation of the thread, one version each time. */
final class EditPresentationTool implements ConversationTool
{
    public function __construct(private ConversationDocuments $documents)
    {
    }

    public function name(): string
    {
        return 'edit_presentation';
    }

    public function definition(): array
    {
        $schema = SlideEdits::schema();

        return [
            'name' => $this->name(),
            'description' => "Travaille sur les diapositives d'une présentation du fil : en ajouter à un endroit précis, les réécrire, les déplacer, les dupliquer, les supprimer, changer le thème, la mise en page, le fond, les notes de l'orateur, la place, la taille ou la couleur des éléments. "
                . "Lis d'abord la présentation avec read_document : elle donne la liste numérotée des diapositives. Regroupe tout ce que demande le créateur dans un seul appel : une nouvelle version est créée. Ne supprime une diapositive que s'il le demande.",
            'input_schema' => [
                'type' => 'object',
                'properties' => ['document_id' => ['type' => 'string', 'description' => "L'identifiant de la présentation."]] + $schema['properties'],
                'required' => ['document_id'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$conversation->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut modifier ses présentations.');
        }
        $id = is_string($input['document_id'] ?? null) ? trim($input['document_id']) : '';
        $document = $this->documents->find($conversation, $id) ?? throw new RuntimeException("Ce fil n'a pas de document {$id}.");
        $version = $this->documents->version($document) ?? throw new RuntimeException("Ce fil n'a pas de document {$id}.");
        if ($document->getLayout() !== 'slides') {
            throw new RuntimeException("Ce document s'affiche en page. Pour en faire une présentation, réécris-le avec write_document et layout « slides ».");
        }
        $done = SlideEdits::apply(...[...SlideDeck::split($version->getContent()), $input]);
        try {
            $version = $this->documents->write(
                $document,
                SlideDeck::join($done['text'], $done['deck']),
                ConversationDocumentVersionEntity::SOURCE_ASSISTANT,
                $version->getNumber(),
            );
        } catch (InvalidArgumentException | DocumentChanged $refused) {
            throw new RuntimeException('Présentation refusée : ' . $refused->getMessage(), previous: $refused);
        }

        return ConversationDocuments::view($version, withContent: false) + [
            'summary' => $done['summary'],
            'slides' => SlideEdits::outline($done['text'], $done['deck']),
            'next' => "La présentation est ouverte dans le canevas, version {$version->getNumber()}.",
        ];
    }
}

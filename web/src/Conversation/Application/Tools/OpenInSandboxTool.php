<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Assistant\Application\SlideDeck;
use Assistant\Application\WorkspaceKnowledge;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationDocuments;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationDocumentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Puts in the sandbox a file that did not come with a message: a document of the canvas, a file made earlier, one of the
 * knowledge base. It goes there as it is: the model neither reads it all nor types it again. The files themselves
 * follow the result, in the thread (ConversationTurns::toolResults).
 */
final class OpenInSandboxTool implements ConversationTool
{
    public const NAME = 'open_in_sandbox';

    private const MOST = 10;

    public function __construct(
        private ConversationAttachments $attachments,
        private ConversationDocuments $documents,
        private WorkspaceKnowledge $knowledge,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Dépose dans ton bac à sable un contenu qui existe déjà, tel quel, sans le retaper : un document du canevas (en Markdown), un fichier que tu as produit plus tôt dans ce fil, un fichier de la base de connaissances (logo, charte, tableau…). '
                . 'Utilise-le avant de transformer un document en Word, PowerPoint ou PDF, de reprendre un ancien fichier, ou d\'en intégrer un dans un autre. '
                . 'Les fichiers joints par le créateur y sont déjà. Sans ids, donne la liste de ce que contient ce fil.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'maxItems' => self::MOST,
                        'description' => 'Les id donnés par cette liste, par read_document, ou par la base de connaissances.',
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $home = $conversation->home();
        if (!$home->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut ouvrir ses fichiers.');
        }
        $ids = array_slice(array_values(array_filter((array) ($input['ids'] ?? []), 'is_string')), 0, self::MOST);
        if ($ids === []) {
            return [
                'files' => array_values(array_map(
                    static fn(ConversationAttachmentEntity $f): array => ['id' => (string) $f->getId(), 'name' => $f->getName(), 'made_by' => $f->getProducedAs() === null ? 'créateur' : 'toi'],
                    array_filter($this->attachments->of($home), static fn(ConversationAttachmentEntity $f): bool => !$f->isInternal()),
                )),
                'documents' => array_map(static fn(ConversationDocumentEntity $d): array => ['id' => (string) $d->getId(), 'title' => $d->getTitle()], $this->documents->of($home)),
            ];
        }
        $files = $problems = [];
        foreach ($ids as $id) {
            $file = $this->find($home, $user, trim($id));
            if ($file === null) {
                $problems[] = "{$id} : introuvable dans ce fil, dans les documents du créateur et dans la base de connaissances.";
            } elseif ($this->attachments->providerCopy($file) === null) {
                $problems[] = "« {$file->getName()} » ne va pas dans le bac à sable : c'est un son, une vidéo, ou plus de 30 Mo.";
            } else {
                $files[] = ['attachment_id' => (string) $file->getId(), 'path' => '$INPUT_DIR/' . ConversationAttachments::sandboxName($file)];
            }
        }
        if ($files === []) {
            throw new RuntimeException(implode(' ', $problems));
        }

        return ['files' => $files] + ($problems === [] ? [] : ['problems' => $problems]);
    }

    private function find(ConversationEntity $home, UserEntity $user, string $id): ?ConversationAttachmentEntity
    {
        $file = array_find($this->attachments->of($home), static fn(ConversationAttachmentEntity $f): bool => (string) $f->getId() === strtolower($id));
        if ($file !== null) {
            return $file;
        }
        $document = $this->documents->find($home, $id);
        $version = $document === null ? null : $this->documents->version($document);
        if ($document !== null && $version !== null) {
            return $this->attachments->copy($home, $document->getTitle() . '.md', SlideDeck::split($version->getContent())[0]);
        }
        try {
            $item = $this->knowledge->getItem($home->getWorkspace(), $id, $user);
        } catch (RuntimeException) {
            return null;
        }
        if (($item['file_url'] ?? null) !== null) {
            $kept = $this->knowledge->readAssetBinary($home->getWorkspace(), $id, $user);

            return $this->attachments->copy($home, $kept['name'], $kept['bytes']);
        }

        return $this->attachments->copy($home, $item['title'] . '.md', (string) $item['extracted_text']);
    }
}

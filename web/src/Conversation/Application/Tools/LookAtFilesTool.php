<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Assistant\Infrastructure\FileTexts;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Shows the agent what it made: the sandbox gives it the bytes of a picture, never the picture. What it copied to its
 * output is ours by then (ConversationAttachments::keepProduced); the pictures follow the result, in the thread
 * (ConversationTurns::toolResults).
 */
final class LookAtFilesTool implements ConversationTool
{
    public const NAME = 'look_at_files';

    private const MOST = 10;
    /** A page read is paid at each of the next answers. */
    private const MOST_PAGES = 20;

    public function __construct(private ConversationAttachments $attachments)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Te montre des fichiers de ton bac à sable tels qu\'on les voit : une image, ou les pages d\'un PDF. C\'est ton seul moyen de les voir : `view` et le code ne te donnent que des octets ou du texte. '
                . 'Sers-t\'en pour contrôler la mise en page d\'un fichier avant de le remettre (un Word, un PowerPoint ou un Excel se convertit d\'abord en PDF), ou pour regarder une image tirée d\'un document. '
                . 'En deux temps : une commande copie ce que tu veux voir dans `$OUTPUT_DIR`, sous un nom qui commence par `' . ConversationAttachments::CHECK . '` (le créateur ne reçoit pas ces fichiers-là) ; puis, quand elle a rendu son résultat, tu appelles cet outil. Demandés ensemble, l\'outil passe avant la commande et ne trouve rien.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'names' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'minItems' => 1,
                        'maxItems' => self::MOST,
                        'description' => 'Les noms donnés dans `$OUTPUT_DIR`, par exemple `' . ConversationAttachments::CHECK . 'rapport.pdf`. ' . self::MOST_PAGES . ' pages au plus par PDF.',
                    ],
                ],
                'required' => ['names'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $home = $conversation->home();
        if (!$home->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut ouvrir ses fichiers.');
        }
        $names = array_slice(array_values(array_filter((array) ($input['names'] ?? []), 'is_string')), 0, self::MOST);
        // Made twice under one name, the last one is the good one.
        $kept = array_reverse($this->attachments->of($home));
        $files = $problems = [];
        foreach ($names as $name) {
            $name = basename(trim($name));
            $file = array_find($kept, static fn(ConversationAttachmentEntity $f): bool => $f->getName() === $name);
            $problem = $file === null
                ? 'pas encore là. Si ta commande est partie en même temps que cet appel, elle a tourné depuis : rappelle cet outil maintenant. Sinon, copie d\'abord le fichier dans `$OUTPUT_DIR`.'
                : $this->problem($file);
            if ($file === null || $problem !== null) {
                $problems[] = "« {$name} » : {$problem}";
            } else {
                $files[] = ['attachment_id' => (string) $file->getId(), 'name' => $name];
            }
        }
        if ($files === []) {
            throw new RuntimeException(implode(' ', $problems) ?: 'Donne le nom d\'au moins un fichier.');
        }

        return ['files' => $files] + ($problems === [] ? [] : ['problems' => $problems]);
    }

    private function problem(ConversationAttachmentEntity $file): ?string
    {
        if (!in_array($file->getKind(), ['image', 'pdf'], true)) {
            return 'ni une image (PNG, JPEG, GIF, WebP) ni un PDF : convertis-le d\'abord en PDF, comme le dit la compétence de son format.';
        }
        if ($file->getKind() === 'pdf') {
            $path = $this->attachments->localCopy($file);
            try {
                $pages = FileTexts::pageCount($path);
            } finally {
                @unlink($path);
            }
            if ($pages > self::MOST_PAGES) {
                return "{$pages} pages : extrais les plus utiles, " . self::MOST_PAGES . ' au plus.';
            }
        }

        return $this->attachments->providerCopy($file) === null ? 'n\'a pas pu être montré. Une image de moins de 5 Mo passe mieux.' : null;
    }
}

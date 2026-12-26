<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\VisualGeneratorService;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Napkin-style AI visual generator available directly in the Creator Chat thread:
 * produces a clean ```visual``` JSON block rendered live as an editable hand-drawn/vector SVG
 * in the conversation or embedded directly inside a document / 16:9 presentation via write_document.
 */
final class GenerateVisualTool implements ConversationTool
{
    public function __construct(
        private VisualGeneratorService $generator,
    ) {
    }

    public function name(): string
    {
        return 'generate_visual';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Dessine un schéma à partir d'un texte, d'une procédure ou d'une idée : étapes, cycle, comparaison, hiérarchie… Le tracé est vectoriel, à main levée par défaut ; le créateur peut le modifier et l'exporter en SVG ou en PNG. "
                . 'Rend un bloc ```visual ...``` à recopier tel quel dans ta réponse ou dans un document (write_document). '
                . 'Pour un graphique tiré de données, utilise ton bac à sable ; pour une photo ou une illustration, generate_scene_images.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'text' => ['type' => 'string', 'description' => 'Le texte, les étapes ou les idées clés à schématiser.'],
                    'instruction' => ['type' => 'string', 'description' => 'Consigne optionnelle (ex. "4 étapes claires", "comparaison avant/après").'],
                    'archetype' => [
                        'type' => 'string',
                        'enum' => VisualGeneratorService::ARCHETYPES,
                        'description' => 'Archétype visuel souhaité (optionnel : choisi automatiquement sinon).',
                    ],
                    'style' => [
                        'type' => 'string',
                        'enum' => ['hand-drawn', 'marker', 'clean', 'editorial', 'blueprint', 'dark'],
                        'description' => 'Style graphique ("hand-drawn" croquis main levée par défaut).',
                    ],
                ],
                'required' => ['text'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$conversation->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut générer un schéma visuel.');
        }

        $spec = $this->generator->generate($conversation->getWorkspace(), $input);
        $json = json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $markdown = "```visual\n{$json}\n```";

        return [
            'visual' => $spec,
            'markdown' => $markdown,
            'next' => "Recopie le bloc ```visual ...``` retourné dans `markdown` tel quel dans ta réponse (ou intègre-le dans write_document pour un document / une présentation 16:9) : il s'affichera directement en schéma vectoriel interactif.",
        ];
    }
}

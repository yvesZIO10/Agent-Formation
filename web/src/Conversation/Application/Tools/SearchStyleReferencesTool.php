<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Application\StyleLibrary;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/**
 * Non-deterministic Style DNA lookup tool.
 *
 * The agent may consult this library freely whenever it wants high-craft motion
 * design inspiration, wants to propose clickable style cards via `ask_questions`,
 * or wants the complete Style DNA blueprint for a direction selected by the creator.
 */
final class SearchStyleReferencesTool implements ConversationTool
{
    public function __construct(
        private StyleLibrary $styles,
    ) {
    }

    public function name(): string
    {
        return 'search_style_references';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Consulte librement la bibliothèque interne de directions artistiques (Style DNA : continuité d\'objet, physique d\'animation, palettes, typographie, rythme musical et anti-clichés). '
                . 'Outil 100 % facultatif et non systématique : appelle-le quand tu veux t\'inspirer de l\'expertise motion design pour l\'intention du créateur, proposer 2–3 cartes de styles avec pastilles couleur (`swatch` + `style_id`) dans `ask_questions`, ou récupérer la fiche Style DNA complète d\'une direction choisie (`style_id`). '
                . 'IMPORTANT : injecte UNIQUEMENT l\'ADN visuel, cinétique et sonore dans le vrai sujet, la langue et les couleurs du créateur — jamais de sujet ni de marque préfabriqués.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'style_id' => [
                        'type' => 'string',
                        'description' => 'Identifiant exact d\'une direction (ex. "editorial-paper-ink", "morph-ui-states") pour obtenir sa fiche Style DNA complète.',
                    ],
                    'query' => [
                        'type' => 'string',
                        'description' => 'Mots-clés libres décrivant l\'intention, le sujet ou l\'ambiance (ex. "lancement SaaS", "mobile scan", "data finance", "sécurité terrain", "éditorial calme").',
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Catégorie optionnelle : Product UI, Éditorial, Typographie, 3D & Spatial, Data & Schémas, Photo & Cinéma, Mobile, Showreel.',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => 14,
                        'description' => 'Nombre maximum de pistes retournées (défaut : 5).',
                    ],
                ],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $styleId = is_string($input['style_id'] ?? null) ? trim($input['style_id']) : '';
        if ($styleId !== '') {
            $found = $this->styles->find($styleId);
            if ($found === null) {
                return [
                    'found' => false,
                    'error' => "Direction artistique « {$styleId} » introuvable.",
                    'available_ids' => array_column($this->styles->all(), 'id'),
                ];
            }

            return [
                'found' => true,
                'style' => $found,
                'reminder' => 'Injecte uniquement cet ADN visuel, cinétique et sonore dans le sujet exact du créateur (sa langue, ses vrais messages et sa palette s\'il en a une).',
            ];
        }

        $query = is_string($input['query'] ?? null) ? trim($input['query']) : null;
        $category = is_string($input['category'] ?? null) ? trim($input['category']) : null;
        $limit = isset($input['limit']) && is_int($input['limit']) ? max(1, min(14, $input['limit'])) : 5;

        $matches = $this->styles->search($query, $category, $limit);

        return [
            'count' => count($matches),
            'categories' => $this->styles->categories(),
            'styles' => array_map(StyleLibrary::summaryOf(...), $matches),
            'tip' => 'Appelle search_style_references(style_id: "...") pour lire l\'ADN complet d\'une direction, ou propose 2–3 de ces styles (avec leurs swatch et style_id) dans ask_questions si le brief est ouvert.',
        ];
    }
}

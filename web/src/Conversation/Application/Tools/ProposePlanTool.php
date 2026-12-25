<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/** The plan of a big work, shown before it starts. It waits for its answer as a card does: ConversationToolbox::CONFIRMED. */
final class ProposePlanTool implements ConversationTool
{
    public function name(): string
    {
        return 'propose_plan';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Montre un plan de travail au créateur et attend son accord. Sers-t\'en avant un gros travail : plusieurs livrables, beaucoup de temps ou de crédits, ou plusieurs chemins qui ne donnent pas le même résultat. '
                . 'Passe-t\'en pour une demande simple, ou quand le créateur a déjà dit comment faire : avance. '
                . 'Renseigne-toi d\'abord (ce qui existe déjà, ses documents) pour que le plan soit juste. Une fois accepté, mène-le au bout sans redemander l\'accord ; les actions qui engagent le créateur gardent leur propre carte.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'Le résultat attendu, en quelques mots.'],
                    'steps' => [
                        'type' => 'array',
                        'minItems' => 2,
                        'maxItems' => 10,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'title' => ['type' => 'string', 'description' => 'Ce que tu feras, en quelques mots simples.'],
                                'detail' => ['type' => 'string', 'description' => 'Ce que cette étape donnera, en une phrase. Optionnel.'],
                            ],
                            'required' => ['title'],
                        ],
                    ],
                    'assumptions' => [
                        'type' => 'array',
                        'maxItems' => 6,
                        'items' => ['type' => 'string'],
                        'description' => 'Ce que tu supposes sans l\'avoir vérifié, pour que le créateur puisse te corriger.',
                    ],
                ],
                'required' => ['title', 'steps'],
            ],
        ];
    }

    /** Called on the click: the work itself starts with the next answer of the agent. */
    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return ['accepted' => 'Le créateur a accepté ce plan. Commence maintenant et mène-le au bout, en tenant le suivi des étapes à jour. Avant de remettre le résultat, fais-le relire (`review`) et corrige-le.'];
    }
}

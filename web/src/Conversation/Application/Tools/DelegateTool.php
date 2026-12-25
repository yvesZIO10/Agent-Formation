<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Application\SubAgents;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/** The agent shares a big work between helpers that work at the same time (SubAgents). */
final class DelegateTool implements ConversationTool
{
    public const NAME = 'delegate';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Partage un gros travail entre des aides qui travaillent en même temps. Chacune a lu toute cette conversation, tes recherches comprises, et fait sa part comme tu la ferais. '
                . 'Utilise-le quand plusieurs parts avancent sans s\'attendre : des recherches sur des sujets différents, plusieurs documents à écrire, une longue liste à traiter ou à vérifier. '
                . 'Un travail court, ou des étapes qui se suivent, vont plus vite sans aide, et chaque aide coûte autant que toi. '
                . 'Une aide ne parle pas au créateur : elle ne pose pas de question et ne lance rien qui demande son clic. '
                . 'Tu reçois leurs rapports ensemble, quand la dernière a fini. Contrôle-les alors, compare-les et rassemble-les : c\'est toi qui réponds du résultat.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'tasks' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => SubAgents::MOST,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'title' => ['type' => 'string', 'description' => 'La part en quelques mots, que le créateur voit avancer : « Tarifs des concurrents ».'],
                                'instructions' => ['type' => 'string', 'description' => 'Ce que l\'aide doit faire, ce qu\'elle laisse aux autres, et ce que son rapport doit contenir pour que tu puisses t\'en servir.'],
                            ],
                            'required' => ['title', 'instructions'],
                        ],
                    ],
                ],
                'required' => ['tasks'],
            ],
        ];
    }

    /** The agent starts them itself, with the thread they go on from (ConversationTurns::call). */
    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        throw new RuntimeException('Les aides ne se lancent que par écrit, dans le fil.');
    }
}

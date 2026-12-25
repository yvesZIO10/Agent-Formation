<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/** The agent has its work read again by someone who did not make it (SubAgents), before it hands it over. */
final class ReviewTool implements ConversationTool
{
    public const NAME = 'review';

    /** For one request of the creator. After that, the agent hands over what it has and says what is left. */
    public const MOST = 2;

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Fait relire ton travail par un relecteur au regard neuf. Il ne lit de cette conversation que les messages du créateur, mot pour mot : ni tes recherches, ni ton raisonnement. Il ouvre ce que tu lui désignes, le compare à la demande et aux sources, et te rend les erreurs à corriger. '
                . 'Utilise-le avant de remettre ce que d\'autres liront ou ce dont dépend une décision : un gros document, un fichier de chiffres, une procédure, un programme de formation, le résultat d\'un plan accepté. '
                . 'Un texte court ou une retouche se relit sans lui, il coûte autant qu\'une aide. '
                . 'Ensuite, corrige ce qui est juste et laisse ce qui ne l\'est pas. Pour une même demande, ' . self::MOST . ' relectures au plus.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'what' => [
                        'type' => 'string',
                        'description' => 'Ce qu\'il doit ouvrir, avec le nom et l\'id de chaque chose (document, fichier de ce fil, formation, quiz…), et les points dont tu doutes. Ne défends pas tes choix : il juge le résultat.',
                    ],
                ],
                'required' => ['what'],
            ],
        ];
    }

    /** The agent starts it itself (ConversationTurns::call). */
    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        throw new RuntimeException('Une relecture ne se lance que par écrit, dans le fil.');
    }
}

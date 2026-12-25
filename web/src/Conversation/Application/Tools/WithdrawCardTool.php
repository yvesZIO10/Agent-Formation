<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/** The agent takes back a card nobody clicked yet, when what it proposes no longer fits. It can never click one. */
final class WithdrawCardTool implements ConversationTool
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversationEvents $events,
    ) {
    }

    public function name(): string
    {
        return 'withdraw_card';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Retire une de tes cartes que le créateur n\'a pas encore cliquée, quand elle ne correspond plus à ce qu\'il veut (il a changé d\'avis, ou tu en proposes une meilleure). Rien n\'est exécuté. Une carte déjà cliquée ne se retire pas.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'card' => ['type' => 'string', 'description' => 'Le numéro `card` donné avec la carte en attente.'],
                ],
                'required' => ['card'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $call = $this->em->getRepository(ConversationToolCallEntity::class)
            ->findOneBy(['conversation' => $conversation, 'toolUseId' => (string) ($input['card'] ?? '')]);
        // At the same moment as a click, one of the two finds it waiting (ConversationTurns::mark).
        if (
            $call === null || $this->em->getConnection()->executeStatement(
                "UPDATE conversation_tool_call SET status = 'cancelled', result = ?, decided_at = NOW() WHERE id = ? AND status = 'pending'",
                [
                    json_encode(['error' => 'Tu as retiré cette carte.', 'withdrawn' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    $call->getId()->getValue()->getBytes(),
                ],
                [ParameterType::STRING, ParameterType::BINARY],
            ) !== 1
        ) {
            throw new RuntimeException('Aucune carte en attente ne porte ce numéro : elle a peut-être déjà été cliquée.');
        }
        $this->em->refresh($call);
        $this->events->append($conversation, 'tool-result', [
            'message_id' => (string) $call->getMessage()->getId(),
            'tool_call_id' => (string) $call->getId(),
            'tool_use_id' => $call->getToolUseId(),
            'name' => $call->getName(),
            'status' => ToolCallStatus::CANCELLED->value,
            'result' => $call->getResult(),
            'confirm' => true,
        ]);

        return ['withdrawn' => true];
    }
}

<?php

declare(strict_types=1);

namespace Assistant\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use ArrayObject;

/**
 * Learner-safe knowledge gap reporter (`learner_record_gap`).
 * Records an unanswered learner question/topic into the turn's gap collector so
 * `LearnerAssistant` stores it with `status = 'unanswered'` + embedding for
 * `UnansweredQuestions` (feeding creators' training backlog).
 */
final class LearnerRecordGapTool implements AgentToolInterface
{
    public function name(): string
    {
        return 'learner_record_gap';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Signale aux créateurs de l'entreprise une question métier ou logicielle qui n'est couverte dans aucune formation ni SOP accessible, afin qu'un tuto ou un process puisse être créé.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'topic' => [
                        'type' => 'string',
                        'description' => 'Sujet court manquant (ex. "Annulation d’un avoir comptable dans Odoo").',
                    ],
                    'question' => [
                        'type' => 'string',
                        'description' => 'La question posée par l’apprenant qui reste sans réponse dans les ressources disponibles.',
                    ],
                ],
                'required' => ['question'],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        $question = mb_substr(trim((string) ($input['question'] ?? '')), 0, 1000);
        $topic = mb_substr(trim((string) ($input['topic'] ?? $question)), 0, 200);
        if ($question === '') {
            return ['recorded' => false, 'message' => 'Question vide.'];
        }

        $gaps = $context->metadata['recorded_gaps'] ?? null;
        if ($gaps instanceof ArrayObject) {
            $gaps->append(['topic' => $topic, 'question' => $question]);
        }

        return [
            'recorded' => true,
            'topic' => $topic,
            'next' => "La lacune a été enregistrée pour les créateurs. Si aucune source accessible ne répond à la question, réponds uniquement INCONNU.",
        ];
    }
}

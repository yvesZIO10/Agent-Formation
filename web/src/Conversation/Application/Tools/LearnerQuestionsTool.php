<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Assistant\Application\UnansweredQuestions;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * The questions of the learners the assistant could not answer (lot 7, PR 3), gathered: ideas of tutorials. Read
 * only, and never who asked: the page shows the names if the company chose it.
 */
final class LearnerQuestionsTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private UnansweredQuestions $questions,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'list_learner_questions';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Liste les questions que les salariés ont posées à l'assistant et auxquelles aucune formation ne répond, regroupées quand elles se ressemblent : "
                . 'chaque groupe est une idée de tuto. Lecture seule, rien ne change. Donne pour chacun la question, ses autres formulations, combien de personnes l\'ont posée. '
                . 'La page Inspiration, dont le lien s\'affiche de lui-même sous l\'outil, permet d\'en faire un tuto : ne recopie aucun chemin.',
            'input_schema' => $this->schema(),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $groups = array_map(static fn(array $g): array => [
            'question' => $g['question'],
            'autres_formulations' => $g['phrasings'],
            'personnes' => $g['people'],
            'fois' => $g['count'],
            'derniere' => date('Y-m-d', $g['last_at']),
        ], $this->questions->of($conversation->getWorkspace())['open']);

        return [
            'groups' => $groups,
            'count' => count($groups),
            'url' => '/app/inspiration?tab=asked',
            'note' => $groups === [] ? "Aucune question sans réponse pour l'instant." : 'Chaque groupe peut devenir un tuto depuis la page Inspiration.',
        ];
    }
}

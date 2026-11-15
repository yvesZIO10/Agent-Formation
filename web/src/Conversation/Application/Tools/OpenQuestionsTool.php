<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Questions;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** The questions of the learners still waiting for an answer kept (lot 6, palier 5, PR 3): read only, nothing changes. */
final class OpenQuestionsTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Questions $questions,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'open_questions';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Liste les questions des apprenants qui attendent encore une réponse retenue, la plus ancienne d'abord : "
                . "la formation, la leçon, qui l'a posée, quand, et combien de réponses elle a déjà. Lecture seule, rien ne change. "
                . "On y répond sur la page Questions, dont le lien s'affiche de lui-même sous l'outil : ne recopie aucun chemin.",
            'input_schema' => $this->schema([]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $open = array_map(static fn(array $q): array => [
            'title' => $q['title'],
            'course' => $q['course']['title'],
            'lesson' => $q['lesson']['title'] ?? null,
            'by' => $q['author'],
            'asked_on' => date('Y-m-d', $q['created_at']),
            'answers' => $q['answers'],
            'url' => "/app/questions?course={$q['course']['id']}&question={$q['id']}",
        ], $this->questions->open($conversation->getWorkspace(), $user));

        return [
            'questions' => $open,
            'count' => count($open),
            'url' => '/app/questions',
            'note' => $open === [] ? 'Aucune question n’attend de réponse.' : 'On y répond, et on retient la bonne réponse, sur la page Questions.',
        ];
    }
}

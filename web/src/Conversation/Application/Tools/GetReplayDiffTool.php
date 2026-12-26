<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Agent\Application\TutorialReplays;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Read-only tool returning the chapter-by-chapter comparison and impacted courses
 * for a tutorial replay (Lot 8, PR 3).
 */
final class GetReplayDiffTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private TutorialReplays $replays,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'get_replay_diff';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Donne ce qui a changé, chapitre par chapitre, quand un tuto a été rejoué sur une nouvelle version du logiciel : les écarts, les formations publiées concernées et ce qui reste à valider. '
                . "Sans `replay_id`, c'est la vérification en cours du tuto de ce fil.",
            'input_schema' => $this->schema([
                'replay_id' => ['type' => 'string', 'description' => 'Identifiant UUID du rejeu (optionnel).'],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $replayId = is_string($input['replay_id'] ?? null) ? trim($input['replay_id']) : '';
        $replay = $replayId !== ''
            ? $this->replays->find($replayId, $conversation->getWorkspace())
            : $this->replays->activeFor($this->request($conversation));

        if ($replay === null) {
            throw new RuntimeException('Aucun rejeu actif ou correspondant trouvé.');
        }

        $cmp = $this->replays->compare($replay);

        return [
            'replay' => $cmp['replay'],
            'impacted_courses' => $cmp['impacted_courses'],
            'chapter_comparisons' => array_map(static fn(array $c): array => [
                'step' => $c['step'],
                'title' => $c['title'],
                'changed' => $c['changed'],
                'status' => $c['status'],
                'change_score' => $c['change_score'],
                'reason' => $c['reason'],
            ], $cmp['chapter_comparisons']),
            'next' => $cmp['replay']['status'] === 'ready_for_validation'
                ? "La nouvelle version est assemblée : invite le créateur à ouvrir Bibliothèque → Mises à jour pour comparer avant/après et cliquer sur Valider."
                : null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Agent\Application\TutorialReplays;
use Agent\Domain\Entities\TrainingRequestEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Queues selective chapter re-recording on the workstation for only the changed chapters
 * of a filmed tutorial (Lot 8, PR 3). Published courses stay untouched until creator validation.
 */
final class StartChapterReplayTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private EntityManagerInterface $em,
        private TutorialReplays $replays,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'start_chapter_replay';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Met en file le ré-enregistrement sélectif d'un ou plusieurs chapitres modifiés d'un tutoriel filmé, "
                . "sans refilmer les chapitres intacts. Peut confirmer un diff existant (replay_id) ou démarrer directement sur un tutoriel (request_id + steps). "
                . 'Les formations publiées gardent la version actuelle tant que le créateur ne valide pas la nouvelle.',
            'input_schema' => $this->schema([
                'replay_id' => ['type' => 'string', 'description' => "UUID d'un rejeu déjà en état diff_ready à envoyer au poste."],
                'request_id' => ['type' => 'string', 'description' => 'UUID du tutoriel (optionnel : défaut = tuto du fil courant).'],
                'steps' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer', 'minimum' => 1],
                    'description' => 'Liste des numéros de chapitres à refilmer (1-indexés). Optionnel si replay_id est déjà en diff_ready.',
                ],
                'target_version' => ['type' => 'string', 'description' => 'Version cible du logiciel (optionnel).'],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $replayId = is_string($input['replay_id'] ?? null) ? trim($input['replay_id']) : '';
        $steps = isset($input['steps']) && is_array($input['steps'])
            ? array_values(array_map('intval', $input['steps']))
            : null;

        if ($replayId !== '') {
            $replay = $this->replays->find($replayId, $workspace);
            if ($replay === null) {
                throw new RuntimeException('Rejeu introuvable dans cette entreprise.');
            }
            $updated = $this->replays->queueChapterRecording($replay, $user, $steps);

            return [
                'replay' => $this->replays->view($updated),
                'next' => "Le poste va refilmer uniquement les chapitres demandés puis les assembler avec les chapitres intacts. Un message préviendra dès que la comparaison avant/après sera prête à valider.",
            ];
        }

        $reqId = is_string($input['request_id'] ?? null) ? trim($input['request_id']) : '';
        if ($reqId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $reqId) === 1) {
            $training = $this->em->find(TrainingRequestEntity::class, new Id($reqId));
            if (!$training instanceof TrainingRequestEntity || !$training->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new RuntimeException('Tutoriel introuvable dans cette entreprise.');
            }
        } else {
            $training = $this->request($conversation);
        }

        if ($steps === null || $steps === []) {
            throw new RuntimeException('Précise la liste des numéros de chapitres à refilmer (steps), ou fournis un replay_id déjà analysé.');
        }

        $targetVersion = is_string($input['target_version'] ?? null) ? $input['target_version'] : null;
        $replay = $this->replays->startChapters($training, $user, $steps, $targetVersion);

        return [
            'replay' => $this->replays->view($replay),
            'next' => 'Le poste va refilmer uniquement les chapitres indiqués. Les formations publiées restent intactes jusqu’à ta validation.',
        ];
    }
}

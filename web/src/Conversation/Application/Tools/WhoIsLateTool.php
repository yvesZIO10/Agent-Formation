<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Tracking;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** Who is late on a mandatory course or path (lot 6, palier 4, PR 3): read only, nothing changes. */
final class WhoIsLateTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Tracking $tracking,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'who_is_late';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Liste les personnes en retard : une formation ou un parcours obligatoire dont l'échéance est passée sans qu'il soit terminé. "
                . "Lecture seule, rien ne change. Donne le nom d'une équipe pour ne voir qu'elle. Le suivi complet est sur la page Suivi, dont le lien s'affiche de lui-même sous l'outil : ne recopie aucun chemin.",
            'input_schema' => $this->schema([
                'team' => ['type' => 'string', 'description' => "Le nom de l'équipe, pour ne voir qu'elle (facultatif)."],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $team = is_string($input['team'] ?? null) && trim($input['team']) !== '' ? $input['team'] : null;
        $late = $this->tracking->late($conversation->getWorkspace(), $team);

        return [
            'late' => $late,
            'count' => count($late),
            'url' => '/app/tracking',
            'note' => $late === [] ? 'Personne n’est en retard.' : 'Le détail de chacun, et ses quiz, est sur la page Suivi.',
        ];
    }
}

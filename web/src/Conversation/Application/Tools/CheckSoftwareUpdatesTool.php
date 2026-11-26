<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Agent\Application\TutorialReplays;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Library;
use Learning\Domain\Entities\SoftwareEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Inspects software freshness across the library or declares a new software version
 * and queues chapter-level dry checks on outdated tutorials (Lot 8, PR 3).
 * Never modifies published courses.
 */
final class CheckSoftwareUpdatesTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Library $library,
        private TutorialReplays $replays,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'check_software_updates';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Consulte l'état de fraîcheur des logiciels et tutos de l'entreprise, ou déclare une nouvelle version "
                . "d'un logiciel et lance une vérification des chapitres sur les tutos obsolètes. Ne modifie jamais les formations publiées "
                . 'avant validation explicite du créateur.',
            'input_schema' => $this->schema([
                'software_id' => ['type' => 'string', 'description' => 'Identifiant UUID du logiciel à vérifier (optionnel : vide pour lister tous les logiciels).'],
                'new_version' => ['type' => 'string', 'description' => 'Nouvelle version à déclarer sur ce logiciel avant de lancer la vérification (ex. « 2026.2 »).'],
                'launch_check' => ['type' => 'boolean', 'description' => 'True pour mettre en file une vérification sur le poste pour les tutos obsolètes de ce logiciel.'],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $softwareId = is_string($input['software_id'] ?? null) ? trim($input['software_id']) : '';

        if ($softwareId === '') {
            $softwares = $this->library->software();
            $activeReplays = $this->replays->list();

            return [
                'software' => $softwares,
                'replays' => array_slice($activeReplays, 0, 20),
            ];
        }

        $software = $this->library->filed(SoftwareEntity::class, $softwareId, $workspace);
        if (!$software instanceof SoftwareEntity) {
            throw new RuntimeException('Logiciel introuvable dans cette entreprise.');
        }

        $newVersion = is_string($input['new_version'] ?? null) && trim($input['new_version']) !== ''
            ? trim($input['new_version'])
            : null;
        if ($newVersion !== null) {
            $this->library->updateSoftware($software, null, $newVersion, true);
        }

        $queued = [];
        if (($input['launch_check'] ?? false) === true) {
            foreach ($this->replays->startForSoftware($software, $user, $newVersion) as $r) {
                $queued[] = $this->replays->view($r);
            }
        }

        $all = $this->library->software();
        $updated = null;
        foreach ($all as $s) {
            if ($s['id'] === (string) $software->getId()) {
                $updated = $s;
                break;
            }
        }

        return [
            'software' => $updated,
            'queued_checks' => count($queued),
            'replays' => $queued,
        ];
    }
}

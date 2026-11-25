<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Where the request of the thread stands: status, current version and its
 * steps, the step the agent is at; once filmed, what its voice says (lot 5, E).
 */
final class GetJobStatusTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private Narrations $narrations,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'get_job_status';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lit l'état de la demande de ce fil : statut, version en cours du scénario et ses étapes, si elle a été répétée, "
                . "l'étape où en est l'agent, et la raison du dernier échec ; une fois la vidéo prête, ce que sa voix dit (voice_over). "
                . 'Appelle-le avant de présenter ou de corriger le scénario ou la vidéo.',
            'input_schema' => $this->schema(),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if ($conversation->getTrainingRequest() === null) {
            return ['status' => 'none', 'next' => 'Aucune demande dans ce fil : crée-la avec create_training_request.'];
        }

        $request = $this->request($conversation);
        $asset = $this->playback->ofRequest($request);
        $extra = $asset?->getStatus() === MediaAssetEntity::READY ? ['voice_over' => $this->narrations->summary($asset)] : [];
        if ($asset?->is2d()) {
            $comp = is_array($asset->getNarration()['composition'] ?? null) ? $asset->getNarration()['composition'] : [];
            $extra['composition_2d'] = [
                'title' => $this->playback->tutorialTitle($asset),
                'duration_ms' => $asset->getDurationMs(),
                'scenes' => $comp['scenes'] ?? [],
                'html' => $comp['html'] ?? '',
            ];
        }

        return $this->requests->progress($request) + $extra;
    }
}

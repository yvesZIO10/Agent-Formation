<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Launches the full server-side HyperFrames render + voice-over + encrypted HLS
 * of a 2D lesson drafted by `draft_2d_video`, after the creator clicks confirm
 * on the preview card (ConversationToolbox::CONFIRMED).
 */
final class Render2dVideoTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private EntityManagerInterface $em,
        private ?PlanEntitlements $entitlements = null,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'render_2d_video';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Propose de lancer le rendu complet de la leçon 2D préparée par draft_2d_video : une carte affiche les images d'aperçu "
                . "et seul le clic du créateur démarre le rendu MP4 + voix off + HLS sur le serveur. Un message annoncera dans ce fil quand la vidéo sera prête.",
            'input_schema' => $this->schema([
                'summary' => ['type' => 'string', 'description' => 'Résumé en une phrase de la leçon 2D à rendre.'],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if ($this->entitlements !== null && !$this->entitlements->enabled($conversation->getWorkspace(), PlanEntitlements::FEATURE_FILM_STUDIO)) {
            throw new ToolRefusal(
                'Le studio de rendu vidéo 2D n’est pas inclus dans le forfait actuel.',
                'Informe le créateur que le propriétaire de l’entreprise peut activer cette capacité dans Configuration › Abonnement.',
            );
        }
        $asset = $this->playback->ofRequest($this->request($conversation));
        if ($asset === null || !$asset->is2d()) {
            throw new RuntimeException("Aucune leçon 2D n'a encore été préparée dans ce fil : utilise d'abord draft_2d_video.");
        }
        if ($asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING && $asset->getAttempts() > 0) {
            throw new RuntimeException('Un rendu 2D est déjà en cours : attends le message qui dira qu’il est prêt.');
        }
        $asset->queue2dRender();
        $this->em->flush();

        return [
            'rendering' => true,
            'next' => 'Le rendu complet de la leçon 2D (HyperFrames + voix off) est lancé sur le serveur : un message dira dans ce fil quand elle sera prête.',
        ];
    }
}

<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Ai\Application\Voice\Voices;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * The montage of the retouches (23/11), from the filmed video: it replaces
 * the video the learners see, so it runs on the click of its card, which
 * shows the preview (ConversationToolbox::CONFIRMED).
 */
final class MountVideoTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private Voices $voices,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'mount_video';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Propose de monter la vidéo avec les retouches faites par edit_video : une carte montre l'aperçu (écran de titre, sous-titres) "
                . "et ce qui change ; seul le clic du créateur lance le montage, jamais une réponse écrite. Le montage remplace la vidéo que voient les apprenants ; "
                . 'un message dira dans ce fil quand il sera prêt.',
            'input_schema' => $this->schema([
                'changes' => ['type' => 'string', 'description' => 'Ce qui change, en une phrase pour le créateur.'],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $asset = $this->playback->ofRequest($this->request($conversation));
        if ($asset === null || $asset->getStatus() !== MediaAssetEntity::READY) {
            throw new RuntimeException("Il n'y a pas encore de vidéo prête pour cette demande.");
        }
        if (!$this->voices->current()->isConfigured()) {
            throw new RuntimeException("Aucune voix off n'est réglée dans l'administration : la vidéo ne peut pas être montée.");
        }
        if ($asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING && $asset->getAttempts() > 0) {
            throw new RuntimeException('Un montage est déjà en cours : attends le message qui dira qu’il est prêt.');
        }
        $asset->queueMontage();
        $this->em->flush();

        return [
            'mounted' => true,
            'next' => 'Le montage est en cours, à partir de la vidéo filmée : un message dira dans ce fil quand il sera prêt.',
        ];
    }
}

<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Application\TrainingRequests;
use Agent\Application\VisualEffects;
use Agent\Domain\Entities\MediaAssetEntity;
use Ai\Application\Voice\Voices;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * The montage of the retouches (23/11 + Chantier 2 visual effects), from the filmed video:
 * it replaces the video the learners see, so it runs on the click of its card, which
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
            'description' => "Propose de monter la vidéo avec les retouches faites par edit_video (voix off, sous-titres, titre et/ou effets visuels animés) : "
                . "une carte montre l'aperçu annoté et ce qui change ; seul le clic du créateur lance le montage, jamais une réponse écrite. "
                . "Le montage remplace la vidéo que voient les apprenants ; un message dira dans ce fil quand il sera prêt.",
            'input_schema' => $this->schema([
                'changes' => ['type' => 'string', 'description' => 'Ce qui change, en une phrase pour le créateur.'],
                'asset_id' => ['type' => 'string', 'description' => "Optionnel : UUID du MediaAsset ciblé (sinon la vidéo du fil)."],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $asset = null;
        $assetId = is_string($input['asset_id'] ?? null) ? trim($input['asset_id']) : '';
        if ($assetId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $assetId) === 1) {
            $candidate = $this->em->find(MediaAssetEntity::class, new Id($assetId));
            if ($candidate instanceof MediaAssetEntity && $candidate->getWorkspace()->getId()->equals($conversation->getWorkspace()->getId())) {
                $asset = $candidate;
            }
        }
        if ($asset === null) {
            $asset = $this->playback->ofRequest($this->request($conversation));
        }
        if ($asset === null || $asset->getStatus() !== MediaAssetEntity::READY) {
            throw new RuntimeException("Il n'y a pas encore de vidéo prête pour cette demande.");
        }
        $fx = VisualEffects::of($asset);
        $hasEffects = $fx['effects'] !== [] || $fx['auto_click_ripples'];
        $keepOriginalAudio = Narrations::audioMode($asset) === Narrations::AUDIO_KEEP_ORIGINAL;
        if (!$this->voices->current()->isConfigured() && !$hasEffects && !$keepOriginalAudio) {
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

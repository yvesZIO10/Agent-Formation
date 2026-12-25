<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\TutorialEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Resolves or creates the 2D/3D Studio video project for a conversation while
 * preserving the link to any filmed desktop/browser tutorial (`linked_filmed`)
 * that previously lived on that thread (Chantier 3 decoupling).
 */
final class Studio2dProjects
{
    /**
     * @param list<array{step:int,start_ms:int,end_ms:int}> $initialChapters
     * @return array{request: TrainingRequestEntity, asset: MediaAssetEntity, linked_filmed: ?array<string,mixed>}
     */
    public static function ensure(
        EntityManagerInterface $em,
        MediaPlayback $playback,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $conversation,
        string $title,
        int $initialDurationMs = 10000,
        array $initialChapters = [['step' => 1, 'start_ms' => 0, 'end_ms' => 10000]],
        bool $updateTitleIfExisting = false,
    ): array {
        $existing = $conversation?->getTrainingRequest();
        $linkedFilmed = null;

        if ($existing !== null && $existing->getSoftware() !== TrainingSoftware::ANIMATION_2D) {
            TrainingTool::oneAtATime($playback, $conversation);
            $filmedAsset = $playback->ofRequest($existing);
            $linkedFilmed = [
                'request_id' => (string) $existing->getId(),
                'asset_id' => $filmedAsset !== null ? (string) $filmedAsset->getId() : null,
                'title' => $existing->getTitle() ?: $existing->getPrompt(),
                'software' => $existing->getSoftware()->value,
            ];
            $request = new TrainingRequestEntity($workspace, $user, $title, TrainingSoftware::ANIMATION_2D);
            $request->entitle($title);
            $request->markServerRendered();
            $em->persist($request);
            $conversation->attach($request);
        } elseif ($existing === null) {
            $request = new TrainingRequestEntity($workspace, $user, $title, TrainingSoftware::ANIMATION_2D);
            $request->entitle($title);
            $request->markServerRendered();
            $em->persist($request);
            $conversation?->attach($request);
        } else {
            $request = $existing;
            if ($updateTitleIfExisting && $title !== '') {
                $request->entitle($title);
                $request->markServerRendered();
                $em->getRepository(TutorialEntity::class)->findOneBy(['trainingRequest' => $request])?->entitle($title);
            }
        }

        $asset = $playback->ofRequest($request);
        if ($asset === null) {
            $asset = MediaAssetEntity::for2d($request, $initialDurationMs, $initialChapters);
            if ($linkedFilmed !== null) {
                $asset->narrate(['linked_filmed' => $linkedFilmed]);
            }
            $em->persist($asset);
        } elseif ($linkedFilmed !== null) {
            $narration = $asset->getNarration() ?? [];
            $narration['linked_filmed'] = $linkedFilmed;
            $asset->narrate($narration);
        } else {
            $stored = $asset->getNarration()['linked_filmed'] ?? null;
            if (is_array($stored)) {
                $linkedFilmed = $stored;
            }
        }

        return [
            'request' => $request,
            'asset' => $asset,
            'linked_filmed' => $linkedFilmed,
        ];
    }
}

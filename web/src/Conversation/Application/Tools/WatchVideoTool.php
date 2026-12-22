<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaAssetVideoExporter;
use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Application\VideoVisionJobs;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\TutorialEntity;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Launches the provider-agnostic asynchronous Video Vision Engine (OpenAI `gpt-6.3-astra` with
 * native audio + temporal zoom + persistent mode by default, or OpenRouter / Anthropic).
 *
 * Supports both uploaded chat video attachments (`training`, `reference`, `analyze`, `qa`)
 * and rendered platform videos (`MediaAssetEntity` — filmed tutorials, 2D lessons, Studio films)
 * for on-demand continuous video + native audio quality audits (`mode = "qa"`).
 */
final class WatchVideoTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private VideoVisionJobs $jobs,
        private EntityManagerInterface $em,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private MediaAssetVideoExporter $exporter,
        private ConversationAttachments $attachments,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function name(): string
    {
        return 'watch_video';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lance le moteur de visionnage vidéo IA en arrière-plan sur une vidéo jointe ou sur une vidéo montée DemoBox "
                . "(écoute native de la piste audio : paroles, ton, hésitations, clics mécaniques, bruit moteur, musique ; "
                . "analyse continue de l'image avec zoom temporel sur les moments clés, et mode persistant pour les vidéos longues). "
                . "En mode `training`, le montage initial démarre sans autre clic. Ne promets pas une confirmation ultérieure pour ce premier montage. Le moteur crée automatiquement le module vidéo DemoBox (chapitres, captures HD aux instants clés, "
                . "script de narration avec mixage/ducking audio terrain, fiche de vigilance et quiz prêt pour `build_course`). "
                . "En mode `qa`, le moteur effectue un contrôle qualité complet de la vidéo montée du fil (tutoriel filmé, leçon 2D ou film) "
                . "ou d'une vidéo ciblée (`asset_id` / `tutorial_id` / `attachment_id`) : synchronisation image et voix off, cartons d'intro et de fin, "
                . "fluidité, cadrage, lisibilité des textes, sous-titres et qualité audio, avec défauts horodatés et pistes de correction. "
                . "N'appelle le mode `qa` que lorsque le créateur demande une vérification qualité (jamais automatiquement après un montage). "
                . "Si le créateur vient de déposer une vidéo sans préciser son objectif, propose-lui D'ABORD le choix via `ask_questions` "
                . "(« Transformer en module de formation », « Utiliser comme référence de style », ou « Juste analyser »), puis appelle cet outil une fois son choix connu. "
                . "Le visionnage tourne en tâche de fond sans bloquer le fil : un message précisera dès qu'il sera prêt.",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'attachment_id' => [
                        'type' => 'string',
                        'description' => 'UUID de la pièce jointe vidéo du fil (optionnel : prend la dernière vidéo jointe si omis hors mode `qa`).',
                    ],
                    'asset_id' => [
                        'type' => 'string',
                        'description' => "Optionnel : UUID d'une vidéo montée (MediaAsset) de l'espace à auditer ou visionner (en mode `qa`, la vidéo montée du fil est sélectionnée automatiquement si omis).",
                    ],
                    'tutorial_id' => [
                        'type' => 'string',
                        'description' => "Optionnel : UUID d'un tutoriel de la bibliothèque dont la vidéo montée doit être auditée ou visionnée.",
                    ],
                    'mode' => [
                        'type' => 'string',
                        'enum' => VideoVisionJobEntity::MODES,
                        'description' => "Objectif du visionnage : `training` (découpage en étapes, gestes fins, sons clés, vigilance, captures HD, script voix off, quiz), `reference` (fiche style/plans/rythme pour s'en inspirer dans un film), `analyze` (compte rendu analytique détaillé), ou `qa` (contrôle qualité complet image + voix off + synchro + transitions + audio d'une vidéo montée ou jointe, sur demande du créateur).",
                    ],
                    'instructions' => [
                        'type' => 'string',
                        'description' => 'Consigne spécifique du créateur (machine concernée, points de sécurité ou points qualité précis à vérifier, public cible, etc.).',
                    ],
                    'persistent' => [
                        'type' => 'boolean',
                        'description' => 'Optionnel : forcer le mode persistant approfondi (omis = automatique selon la durée de la vidéo et les réglages).',
                    ],
                ],
                'required' => ['mode'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->run($conversation, $user, $input);
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || $context->conversation === null) {
            throw new RuntimeException('Cet outil s’utilise depuis une conversation créateur authentifiée.');
        }

        return $this->run($context->conversation, $context->user, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        if ($this->entitlements !== null && !$this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_VIDEO_VISION)) {
            throw new ToolRefusal(
                'Le moteur de visionnage vidéo IA n’est pas inclus dans le forfait actuel.',
                'Informe le créateur que le propriétaire de l’entreprise peut activer cette capacité dans Configuration › Abonnement.',
            );
        }
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur de cet espace peut lancer le visionnage d’une vidéo.');
        }

        $mode = is_string($input['mode'] ?? null) ? trim($input['mode']) : VideoVisionJobEntity::MODE_TRAINING;
        if (!in_array($mode, VideoVisionJobEntity::MODES, true)) {
            $mode = VideoVisionJobEntity::MODE_TRAINING;
        }

        $instructions = is_string($input['instructions'] ?? null) ? trim($input['instructions']) : null;
        $persistent = isset($input['persistent']) && is_bool($input['persistent']) ? $input['persistent'] : null;

        [$attachment, $assetId, $targetLabel] = $this->resolveTarget($conversation, $mode, $input);

        if ($assetId !== null) {
            $active = $this->jobs->findActiveForAsset($conversation, $assetId, $mode);
            if ($active !== null) {
                return $this->toolResponse($active, $targetLabel);
            }
        }

        $job = $this->jobs->enqueue($conversation, $attachment, $user, $mode, $instructions, $persistent, $assetId);

        return $this->toolResponse($job, $targetLabel);
    }

    /** @return array<string,mixed> */
    private function toolResponse(VideoVisionJobEntity $job, string $targetLabel): array
    {
        $mode = $job->getMode();

        return array_filter([
            'job_id' => (string) $job->getId(),
            'attachment_id' => (string) $job->getAttachment()->getId(),
            'attachment_name' => $targetLabel,
            'asset_id' => $job->getAssetId(),
            'mode' => $mode,
            'status' => $job->getStatus(),
            'persistent' => $job->isPersistent(),
            'next' => match ($mode) {
                VideoVisionJobEntity::MODE_TRAINING => "Le visionnage approfondi de « {$targetLabel} » est lancé en arrière-plan (audio natif, gestes fins, points de vigilance, script et quiz). Un message apparaîtra dans ce fil dès que le dossier sera prêt ; informe simplement le créateur en une phrase.",
                VideoVisionJobEntity::MODE_REFERENCE => "L’analyse de référence de « {$targetLabel} » (plans, paroles, son, style visuel, rythme) est lancée en arrière-plan. Un message préviendra dès qu’elle sera prête.",
                VideoVisionJobEntity::MODE_QA => "Le contrôle qualité complet de « {$targetLabel} » (image continue, synchronisation voix off, transitions, sous-titres et audio) est lancé en arrière-plan. Un rapport horodaté apparaîtra dans ce fil dès qu’il sera terminé ; préviens simplement le créateur en une phrase.",
                default => "L’analyse de « {$targetLabel} » est lancée en arrière-plan. Un message apparaîtra dans ce fil dès qu’elle sera terminée.",
            },
        ], static fn(mixed $v): bool => $v !== null);
    }

    /**
     * Resolves either an uploaded chat attachment or a rendered `MediaAssetEntity`.
     * In `qa` mode without an explicit `attachment_id`, the thread's rendered video takes priority
     * over any raw uploaded clip so QA inspects the exact final mounted video.
     *
     * @param array<string,mixed> $input
     * @return array{0:ConversationAttachmentEntity,1:?Id,2:string}
     */
    private function resolveTarget(ConversationEntity $conversation, string $mode, array $input): array
    {
        $explicitAttachmentId = is_string($input['attachment_id'] ?? null) ? trim($input['attachment_id']) : '';
        $explicitAssetId = is_string($input['asset_id'] ?? null) ? trim($input['asset_id']) : '';
        $explicitTutorialId = is_string($input['tutorial_id'] ?? null) ? trim($input['tutorial_id']) : '';

        if ($explicitAttachmentId !== '') {
            $att = $this->resolveVideoAttachment($conversation, $explicitAttachmentId);

            return [$att, null, $att->getName()];
        }

        if ($explicitAssetId !== '' || $explicitTutorialId !== '') {
            $asset = $this->resolveAsset($conversation, $explicitAssetId, $explicitTutorialId);

            return $this->materializeAssetTarget($conversation, $asset, $mode);
        }

        if ($mode === VideoVisionJobEntity::MODE_QA) {
            $asset = $this->resolveConversationAsset($conversation);
            if ($asset instanceof MediaAssetEntity) {
                return $this->materializeAssetTarget($conversation, $asset, $mode);
            }
        }

        $latestAttachment = $this->findLatestVideoAttachment($conversation);
        if ($latestAttachment instanceof ConversationAttachmentEntity) {
            return [$latestAttachment, null, $latestAttachment->getName()];
        }

        $asset = $this->resolveConversationAsset($conversation);
        if ($asset instanceof MediaAssetEntity) {
            return $this->materializeAssetTarget($conversation, $asset, $mode);
        }

        throw new ToolRefusal(
            'Aucune vidéo n’est disponible dans ce fil.',
            'Demande au créateur de déposer une vidéo, de monter d’abord le tutoriel, ou indique un asset_id / tutorial_id.',
        );
    }

    /**
     * Exports a rendered `MediaAssetEntity` to an MP4 snapshot attachment ready for the Video Vision Engine.
     *
     * @return array{0:ConversationAttachmentEntity,1:Id,2:string}
     */
    private function materializeAssetTarget(ConversationEntity $conversation, MediaAssetEntity $asset, string $mode): array
    {
        $title = trim($this->playback->tutorialTitle($asset));
        if ($title === '') {
            $title = 'Vidéo montée';
        }

        // Short-circuit before exporting HLS if an active job for this exact asset & mode already exists.
        $active = $this->jobs->findActiveForAsset($conversation, $asset->getId(), $mode);
        if ($active !== null) {
            return [$active->getAttachment(), $asset->getId(), $title];
        }

        $tmpMp4 = $this->exporter->exportToTempMp4($asset);
        try {
            $safeTitle = mb_substr(preg_replace('/[\r\n\t]+/', ' ', $title) ?: 'Vidéo', 0, 140);
            $fileName = $mode === VideoVisionJobEntity::MODE_QA
                ? "Contrôle qualité - {$safeTitle}.mp4"
                : "{$safeTitle}.mp4";
            $attachment = $this->attachments->storeFromLocalFile($conversation, $tmpMp4, $fileName, 'video/mp4');
        } finally {
            @unlink($tmpMp4);
        }

        return [$attachment, $asset->getId(), $title];
    }

    private function resolveAsset(ConversationEntity $conversation, string $assetId, string $tutorialId): MediaAssetEntity
    {
        $workspace = $conversation->getWorkspace();

        if ($assetId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $assetId) === 1) {
            $asset = $this->em->find(MediaAssetEntity::class, new Id($assetId));
            if ($asset instanceof MediaAssetEntity && $asset->getWorkspace()->getId()->equals($workspace->getId())) {
                return $asset;
            }
            throw new ToolRefusal(
                'La vidéo demandée est introuvable dans cet espace.',
                'Vérifie l’asset_id parmi les vidéos montées de cet espace.',
            );
        }

        if ($tutorialId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $tutorialId) === 1) {
            $tutorial = $this->em->find(TutorialEntity::class, new Id($tutorialId));
            if ($tutorial instanceof TutorialEntity && $tutorial->getWorkspace()->getId()->equals($workspace->getId())) {
                $asset = $this->playback->ofRequest($tutorial->getTrainingRequest());
                if ($asset instanceof MediaAssetEntity) {
                    return $asset;
                }
            }
            $asked = $this->em->find(TrainingRequestEntity::class, new Id($tutorialId));
            if ($asked instanceof TrainingRequestEntity && $asked->getWorkspace()->getId()->equals($workspace->getId())) {
                $asset = $this->playback->ofRequest($asked);
                if ($asset instanceof MediaAssetEntity) {
                    return $asset;
                }
            }
            throw new ToolRefusal(
                'Le tutoriel demandé ou sa vidéo associée est introuvable dans cet espace.',
                'Vérifie le tutorial_id avec find_tutorials.',
            );
        }

        throw new ToolRefusal(
            'Identifiant vidéo invalide.',
            'Fournis un asset_id ou tutorial_id au format UUID valide.',
        );
    }

    private function resolveConversationAsset(ConversationEntity $conversation): ?MediaAssetEntity
    {
        $req = $conversation->getTrainingRequest();
        if ($req === null || !$req->getWorkspace()->getId()->equals($conversation->getWorkspace()->getId())) {
            return null;
        }
        $asset = $this->playback->ofRequest($req);
        if (!$asset instanceof MediaAssetEntity) {
            return null;
        }
        $hasOutput = is_string($asset->getOutput()['mp4'] ?? null)
            || (is_array($asset->getOutput()['renditions'] ?? null) && $asset->getOutput()['renditions'] !== [])
            || trim($asset->sourceKey()) !== '';

        return $hasOutput ? $asset : null;
    }

    private function resolveVideoAttachment(ConversationEntity $conversation, string $id): ConversationAttachmentEntity
    {
        if (preg_match('/\A[0-9a-f-]{36}\z/i', $id) === 1) {
            $found = $this->em->find(ConversationAttachmentEntity::class, new Id($id));
            if ($found instanceof ConversationAttachmentEntity && $found->getConversation() === $conversation && $found->getKind() === 'video') {
                return $found;
            }
        }

        throw new ToolRefusal(
            'La vidéo demandée est introuvable dans cette conversation.',
            'Vérifie l’attachment_id parmi les vidéos déposées dans ce fil.',
        );
    }

    private function findLatestVideoAttachment(ConversationEntity $conversation): ?ConversationAttachmentEntity
    {
        $attachments = $this->em->getRepository(ConversationAttachmentEntity::class)->findBy(
            ['conversation' => $conversation, 'kind' => 'video'],
            ['createdAt' => 'DESC'],
            10,
        );

        // Prefer creator-uploaded attachments (attached to a chat message) over internal QA snapshots.
        foreach ($attachments as $att) {
            if ($att->getMessage() !== null) {
                return $att;
            }
        }

        return $attachments[0] ?? null;
    }
}

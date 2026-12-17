<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Application\VisualEffects;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\TutorialEntity;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Inspects a filmed desktop/browser tutorial (chapters, step click coordinates,
 * sanitized telemetry, voice-over, current visual effects) and returns `preview_keys`
 * so Claude Vision actually sees the recorded frames before deciding which kinetic
 * effects (`arrow`, `callout`, `spotlight`, `ripple`, `zoom`, `blur`, `keystroke`,
 * `motion_insert`) will genuinely help learners.
 */
final class InspectRecordedVideoTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private MediaPlayback $playback,
        private Narrations $narrations,
        private MediaStore $store,
        private EntityManagerInterface $em,
        private WorkspaceMembershipRepositoryInterface $memberships,
    ) {
    }

    public function name(): string
    {
        return 'inspect_recorded_video';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Inspecte une vidéo tutorielle enregistrée (celle du fil en cours, ou un tutoriel/asset précis de la bibliothèque) : "
                . "retourne ses chapitres horodatés, les coordonnées normalisées [x, y] de chaque clic, le scénario de chaque étape, "
                . "la télémétrie sanitisée éventuelle, l'état de la voix off, les effets visuels déjà posés, et les captures réelles "
                . "visibles par Vision. Appelle cet outil avant de décider ou d'ajuster des effets visuels avec edit_video.",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'asset_id' => [
                        'type' => 'string',
                        'description' => "Optionnel : UUID d'un MediaAsset précis de l'espace (sinon la vidéo du fil courant).",
                    ],
                    'tutorial_id' => [
                        'type' => 'string',
                        'description' => "Optionnel : UUID d'un tutoriel de la bibliothèque à inspecter.",
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->inspect(
            $conversation->getWorkspace(),
            $user,
            $conversation,
            $input,
        );
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Seul un créateur authentifié peut inspecter une vidéo.');
        }
        if (!isset($input['asset_id']) && is_string($context->metadata['asset_id'] ?? null)) {
            $input['asset_id'] = $context->metadata['asset_id'];
        }

        return $this->inspect(
            $context->workspace,
            $context->user,
            $context->conversation,
            $input,
        );
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function inspect(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $conversation,
        array $input,
    ): array {
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur de cet espace peut inspecter les vidéos de post-production.');
        }

        $asset = $this->resolveAsset($workspace, $conversation, $input);
        $allowedProcessing = ($asset->isIngested() || $asset->getSimulationManifest() !== null)
            && $asset->getStatus() === MediaAssetEntity::PROCESSING;
        if ($asset->getStatus() !== MediaAssetEntity::READY && !$allowedProcessing) {
            throw new RuntimeException("La vidéo n'est pas encore prête (statut : {$asset->getStatus()}).");
        }

        $chapters = $asset->getNarration()['filmed'] ?? $asset->getChapters();
        $stepsMeta = is_array($asset->getSteps()) ? $asset->getSteps() : [];
        $simManifest = $asset->getSimulationManifest();
        $simSteps = is_array($simManifest) && is_array($simManifest['steps'] ?? null)
            ? array_values($simManifest['steps'])
            : [];
        $scenarioSteps = is_array($asset->getScenario()?->getScenario()['etapes'] ?? null)
            ? $asset->getScenario()->getScenario()['etapes']
            : [];

        $stepDetails = [];
        foreach ($chapters as $ch) {
            $stepNo = (int) ($ch['step'] ?? 0);
            if ($stepNo <= 0) {
                continue;
            }
            $meta = is_array($stepsMeta[(string) $stepNo] ?? null) ? $stepsMeta[(string) $stepNo] : [];
            $sc = is_array($scenarioSteps[$stepNo - 1] ?? null) ? $scenarioSteps[$stepNo - 1] : [];
            $simStep = is_array($simSteps[$stepNo - 1] ?? null) ? $simSteps[$stepNo - 1] : [];
            $point = is_array($meta['point'] ?? null) ? $meta['point'] : null;
            if (
                $point === null
                && is_array($simStep['norm_rect'] ?? null)
                && isset($simStep['norm_rect']['cx'], $simStep['norm_rect']['cy'])
            ) {
                $point = [round((float) $simStep['norm_rect']['cx'], 4), round((float) $simStep['norm_rect']['cy'], 4)];
            }
            $entry = [
                'step' => $stepNo,
                'start_ms' => (int) ($ch['start_ms'] ?? 0),
                'end_ms' => (int) ($ch['end_ms'] ?? 0),
                'click_ms' => isset($ch['click_ms']) ? (int) $ch['click_ms'] : null,
                'title' => is_string($sc['titre'] ?? null) ? $sc['titre'] : null,
                'action' => is_string($sc['action'] ?? null) ? $sc['action'] : null,
                'target' => is_string($sc['cible'] ?? null) ? $sc['cible'] : null,
                'expected' => is_string($sc['attendu'] ?? null) ? $sc['attendu'] : null,
                'gesture' => is_string($sc['geste'] ?? null) && $sc['geste'] !== '' ? $sc['geste'] : null,
                'warnings' => is_array($sc['vigilance'] ?? null) && $sc['vigilance'] !== [] ? $sc['vigilance'] : null,
                'audio_cues' => is_array($sc['reperes_sonores'] ?? null) && $sc['reperes_sonores'] !== [] ? $sc['reperes_sonores'] : null,
                'point' => $point,
                'screen_change' => isset($meta['change']) && is_numeric($meta['change']) ? round((float) $meta['change'], 3) : null,
            ];
            $stepDetails[] = array_filter($entry, static fn(mixed $v): bool => $v !== null);
        }

        // Load sanitized telemetry JSON if captured by the desktop workstation.
        $telemetry = null;
        $telemetryFile = is_string($stepsMeta['_telemetry']['file'] ?? null) ? $stepsMeta['_telemetry']['file'] : null;
        if ($telemetryFile !== null && $telemetryFile !== '') {
            $raw = $this->store->read($asset->prefix() . 'hls/' . $telemetryFile);
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $events = is_array($decoded['events'] ?? null) ? array_slice($decoded['events'], 0, 60) : [];
                    $telemetry = [
                        'version' => (int) ($decoded['version'] ?? 1),
                        'event_count' => is_array($decoded['events'] ?? null) ? count($decoded['events']) : 0,
                        'events' => $events,
                    ];
                }
            }
        }

        // Collect real visual frames for Claude Vision (`ConversationTurns::hydratePreviewVision` & `AgentRuntime`).
        $previewKeys = $this->collectPreviewKeys($asset, $chapters, $stepsMeta);

        $videoVision = is_array($asset->getNarration()['video_vision'] ?? null)
            ? $asset->getNarration()['video_vision']
            : null;

        return array_filter([
            'asset_id' => (string) $asset->getId(),
            'request_id' => (string) $asset->getTrainingRequest()->getId(),
            'status' => $asset->getStatus(),
            'title' => $this->playback->tutorialTitle($asset),
            'is_2d' => $asset->is2d(),
            'is_ingested' => $asset->isIngested(),
            'software' => $asset->getTrainingRequest()->getSoftware()->value,
            'application' => $asset->getTrainingRequest()->getApplication(),
            'duration_ms' => $asset->getDurationMs(),
            'chapters' => $stepDetails,
            'telemetry' => $telemetry,
            'voice_over' => $this->narrations->summary($asset),
            'visual_effects' => VisualEffects::of($asset),
            'video_vision' => $videoVision,
            'retouch_status' => $asset->getRetouch(),
            'frames_attached' => count($previewKeys),
            'preview_keys' => $previewKeys,
            'next' => $asset->getStatus() !== MediaAssetEntity::READY
                ? 'Les captures HD et le dossier complet sont déjà disponibles ci-dessus ; la préparation lecteur/HLS se termine en arrière-plan. '
                    . 'Dès que la vidéo est prête, tu peux ajuster la voix off, le mixage audio terrain (`audio_mode`), ou les repères visuels avec edit_video, '
                    . 'proposer mount_video (1 clic), ou assembler la formation complète via build_course (avec `request_id`, `video_vision.vigilance_sheet_markdown` et `video_vision.course_quiz`).'
                : ($asset->isIngested()
                    ? 'Observe les captures HD, les coordonnées [x, y] (0..1), le `audio_mode` actif (ducking audio terrain) et le dossier `video_vision`. '
                        . 'Tu peux ajuster la voix off, `audio_mode` (`duck_original_under_voiceover` | `keep_original_only` | `replace_with_voiceover`), '
                        . 'ou les effets visuels via edit_video puis proposer mount_video (1 clic), ET/OU assembler la formation complète via build_course '
                        . 'en combinant la leçon vidéo (`request_id`), la fiche écrite (`video_vision.vigilance_sheet_markdown`) et le quiz pré-construit (`video_vision.course_quiz`).'
                    : 'Observe les images réelles et les coordonnées [x, y] (0..1) des étapes. '
                        . 'Tu peux appliquer ou ajuster des effets ciblés (arrow, callout, spotlight, ripple, zoom, blur, keystroke, motion_insert) et la voix off '
                        . 'via edit_video (sans rien monter), proposer mount_video pour validation 1 clic du créateur, ou assembler le module complet via build_course.'),
        ], static fn(mixed $v): bool => $v !== null);
    }

    /** @param array<string,mixed> $input */
    private function resolveAsset(
        WorkspaceEntity $workspace,
        ?ConversationEntity $conversation,
        array $input,
    ): MediaAssetEntity {
        $assetId = is_string($input['asset_id'] ?? null) ? trim($input['asset_id']) : '';
        if ($assetId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $assetId) === 1) {
            $asset = $this->em->find(MediaAssetEntity::class, new Id($assetId));
            if ($asset instanceof MediaAssetEntity && $asset->getWorkspace()->getId()->equals($workspace->getId())) {
                return $asset;
            }
            throw new RuntimeException('Vidéo introuvable dans cet espace.');
        }

        $tutorialId = is_string($input['tutorial_id'] ?? null) ? trim($input['tutorial_id']) : '';
        if ($tutorialId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $tutorialId) === 1) {
            $tutorial = $this->em->find(TutorialEntity::class, new Id($tutorialId));
            if ($tutorial instanceof TutorialEntity && $tutorial->getWorkspace()->getId()->equals($workspace->getId())) {
                $asset = $this->playback->ofRequest($tutorial->getTrainingRequest());
                if ($asset instanceof MediaAssetEntity) {
                    return $asset;
                }
            }
            // `find_tutorials` names a tutorial by the id of its request: found by that id too.
            $asked = $this->em->find(\Agent\Domain\Entities\TrainingRequestEntity::class, new Id($tutorialId));
            if ($asked instanceof \Agent\Domain\Entities\TrainingRequestEntity && $asked->getWorkspace()->getId()->equals($workspace->getId())) {
                $asset = $this->playback->ofRequest($asked);
                if ($asset instanceof MediaAssetEntity) {
                    return $asset;
                }
            }
            throw new RuntimeException('Tutoriel ou vidéo associée introuvable dans cet espace.');
        }

        if ($conversation !== null && $conversation->getTrainingRequest() !== null) {
            $req = $conversation->getTrainingRequest();
            if ($req->getWorkspace()->getId()->equals($workspace->getId())) {
                $asset = $this->playback->ofRequest($req);
                if ($asset instanceof MediaAssetEntity) {
                    return $asset;
                }
            }
        }

        throw new ToolRefusal(
            "Aucune vidéo enregistrée n'est liée à ce fil.",
            "Indique un tutorial_id (via find_tutorials) ou un asset_id, ou filme d'abord le tutoriel.",
        );
    }

    /**
     * Picks up to 12 informative frames so Claude Vision sees both the recorded screens
     * and any already-rendered annotated preview frames.
     *
     * @param list<array<string,mixed>> $chapters
     * @param array<string,mixed> $stepsMeta
     * @return list<array{scene:int,key:string}>
     */
    private function collectPreviewKeys(MediaAssetEntity $asset, array $chapters, array $stepsMeta): array
    {
        $prefix = $asset->prefix() . 'hls/';
        $keys = [];
        $seen = [];
        $add = static function (int $scene, string $file) use (&$keys, &$seen, $prefix): void {
            if ($file === '' || isset($seen[$file]) || count($keys) >= 12) {
                return;
            }
            $seen[$file] = true;
            $keys[] = ['scene' => $scene, 'key' => $prefix . $file];
        };

        // 1. Latest rendered retouch/effect preview frames (if any) first so Claude can inspect its own overlays.
        $previewFrames = $asset->getNarration()['preview']['images']['frames'] ?? [];
        if (is_array($previewFrames)) {
            foreach (array_slice($previewFrames, 0, 4) as $i => $file) {
                if (is_string($file)) {
                    $add($i + 1, $file);
                }
            }
        }

        // 2. Recorded step captures (`avant_K.jpg` or guide/thumbnail frames per chapter).
        $output = $asset->getOutput();
        $guideImgs = is_array($output['guide'] ?? null) ? $output['guide'] : [];
        $thumbs = is_array($output['thumbnails'] ?? null) ? $output['thumbnails'] : [];

        foreach ($chapters as $ch) {
            $stepNo = (int) ($ch['step'] ?? 0);
            if ($stepNo <= 0) {
                continue;
            }
            $meta = is_array($stepsMeta[(string) $stepNo] ?? null) ? $stepsMeta[(string) $stepNo] : [];
            $file = null;
            if (is_string($meta['before'] ?? null) && $meta['before'] !== '') {
                $file = $meta['before'];
            } elseif (is_string($guideImgs[(string) $stepNo] ?? null) && $guideImgs[(string) $stepNo] !== '') {
                $file = $guideImgs[(string) $stepNo];
            } elseif (is_string($thumbs[(string) $stepNo] ?? null) && $thumbs[(string) $stepNo] !== '') {
                $file = $thumbs[(string) $stepNo];
            }
            if ($file !== null) {
                $add($stepNo, $file);
            }
        }

        // 3. Cloud Capture before-action step screenshots (full S3 keys stored in simulation_manifest).
        $simManifest = $asset->getSimulationManifest();
        $simSteps = is_array($simManifest) && is_array($simManifest['steps'] ?? null)
            ? array_values($simManifest['steps'])
            : [];
        if ($keys === [] && $simSteps !== []) {
            foreach ($simSteps as $idx => $sStep) {
                $fullKey = is_array($sStep) && is_string($sStep['before_image_key'] ?? null) ? trim($sStep['before_image_key']) : '';
                if ($fullKey === '' || isset($seen[$fullKey]) || count($keys) >= 12) {
                    continue;
                }
                $seen[$fullKey] = true;
                $keys[] = ['scene' => $idx + 1, 'key' => $fullKey];
            }
        }

        // 4. Fallback to poster if no per-step capture exists.
        if ($keys === [] && is_string($output['poster'] ?? null) && $output['poster'] !== '') {
            $add(1, $output['poster']);
        } elseif ($keys === [] && is_string($output['poster_key'] ?? null) && $output['poster_key'] !== '') {
            $keys[] = ['scene' => 1, 'key' => $output['poster_key']];
        }

        return $keys;
    }
}

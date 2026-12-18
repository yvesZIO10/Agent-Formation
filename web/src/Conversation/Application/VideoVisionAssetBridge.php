<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Application\MediaAssets;
use Agent\Application\VisualEffects;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Ai\Infrastructure\VideoVision\FfmpegVideoInspector;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Throwable;

/**
 * Step 2 Bridge: turns a completed `training` VideoVisionJob dossier into a first-class
 * DemoBox `MediaAssetEntity` (`TrainingSoftware::INGESTED_VIDEO`) + `TrainingRequestEntity`
 * + `TrainingScenarioEntity`:
 * - Streams raw video into `media/{workspace}/{asset}/source.mp4` (O(1) RAM, up to 2 GB).
 * - Extracts Full-HD keyframes (`avant_K.jpg` at `key_moment_ms` + `apres_K.jpg` at step end).
 * - Maps `[x, y]` targets onto `$asset->steps` (unlocking magnifier zoom in `GuidePages` & Vision).
 * - Pre-populates `narration.filmed`, `narration.edits.texts`, validated `narration.edits.visual_effects`,
 *   and `narration.video_vision` (audio cues, vigilance points, quiz, recommended audio mode for Step 3).
 * - Queues `MediaAssetEntity::PROCESSING` so `media-worker` builds encrypted HLS, mounts voice-over
 *   + overlays, and renders the illustrated PDF guide, slides, PNG cards and step clips automatically.
 */
final class VideoVisionAssetBridge
{
    private const MAX_STEPS = 40;
    private const MAX_EFFECTS = 12;
    private const MAX_EFFECTS_PER_STEP = 2;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private FfmpegVideoInspector $inspector,
        private QuotaService $quotas,
        private ?ConversationAttachments $attachments = null,
    ) {
    }

    /**
     * @return array{asset:MediaAssetEntity,request:TrainingRequestEntity,keyframes:int,effects:int}|null
     */
    public function bridge(VideoVisionJobEntity $job, string $localPath): ?array
    {
        if (
            $job->getMode() !== VideoVisionJobEntity::MODE_TRAINING
            || !$this->store->isConfigured()
            || !is_file($localPath)
        ) {
            return null;
        }

        // Idempotent: reuse already-linked asset if present.
        if ($job->getAssetId() !== null) {
            $existing = $this->em->find(MediaAssetEntity::class, new Id($job->getAssetId()));
            if ($existing instanceof MediaAssetEntity) {
                return [
                    'asset' => $existing,
                    'request' => $existing->getTrainingRequest(),
                    'keyframes' => (int) ($existing->getNarration()['video_vision']['keyframes_count'] ?? 0),
                    'effects' => count(VisualEffects::of($existing)['effects']),
                ];
            }
        }

        $structured = $job->getStructuredResult();
        if (!is_array($structured)) {
            return null;
        }
        $rawSteps = is_array($structured['steps'] ?? null) ? array_values(array_filter($structured['steps'], 'is_array')) : [];
        if ($rawSteps === []) {
            return null;
        }

        $size = (int) @filesize($localPath);
        $sha256 = $size > 0 ? hash_file('sha256', $localPath) : false;
        if ($size <= 0 || !is_string($sha256) || strlen($sha256) !== 64) {
            return null;
        }

        $facts = $job->getFacts() ?? $this->inspector->measure($localPath);
        $durationMs = $job->getDurationMs();
        if ($durationMs === null || $durationMs <= 0) {
            $durSec = isset($facts['duration']) && is_numeric($facts['duration']) ? (float) $facts['duration'] : 0.0;
            $durationMs = (int) round($durSec * 1000.0);
        }
        $durationMs = max(1000, min(MediaAssets::MAX_DURATION_MS, $durationMs));
        $viewport = self::parseViewport(is_string($facts['size'] ?? null) ? $facts['size'] : null);

        $conversation = $job->getConversation();
        $workspace = $job->getWorkspace();
        $user = $job->getRequestedBy() ?? $conversation->getOwner();

        // Storage quota check (never fail the already-completed Vision analysis if storage is full).
        if (!$this->quotas->consume($workspace, Quota::STORAGE_BYTES, $size)) {
            return null;
        }

        $summary = is_array($structured['summary'] ?? null) ? $structured['summary'] : [];
        $fallbackTitle = (string) pathinfo($job->getAttachment()->getName(), PATHINFO_FILENAME);
        $rawTitle = trim((string) ($summary['title'] ?? '')) ?: ($fallbackTitle !== '' ? $fallbackTitle : 'Module vidéo');
        $title = mb_substr($rawTitle, 0, 80);

        $machineOrTool = trim((string) ($summary['machine_or_tool'] ?? ''));
        $application = $machineOrTool !== '' ? mb_substr($machineOrTool, 0, 255) : null;

        $objective = trim((string) ($summary['objective'] ?? ''));
        $subject = trim((string) ($summary['subject'] ?? ''));
        $promptText = trim(implode(' — ', array_filter([$title, $objective !== '' ? $objective : $subject])));
        $promptText = mb_substr($promptText !== '' ? $promptText : $title, 0, 4000);

        // Sort steps chronologically and normalize timestamps strictly inside [0, durationMs].
        usort($rawSteps, static fn(array $a, array $b): int => ((int) ($a['start_ms'] ?? 0)) <=> ((int) ($b['start_ms'] ?? 0)));
        $rawSteps = array_slice($rawSteps, 0, self::MAX_STEPS);

        $normalized = self::normalizeSteps($rawSteps, $durationMs);
        $etapes = $normalized['etapes'];
        $chapters = MediaAssets::chapters($normalized['chapters'], $durationMs, count($etapes));
        $stepMetaByNo = $normalized['meta'];

        $introScript = self::cleanScript((string) ($summary['introduction_script'] ?? ''));
        $outroScript = self::cleanScript((string) ($summary['conclusion_script'] ?? ''));

        $scenario = [
            'titre' => $title,
            'source' => 'video_vision',
            'machine' => $application,
            'introduction' => $introScript,
            'conclusion' => $outroScript,
            'rejouable' => true,
            'etapes' => $etapes,
        ];

        $request = new TrainingRequestEntity($workspace, $user, $promptText, TrainingSoftware::INGESTED_VIDEO, null, $application);
        $request->entitle($title);
        $request->initializeIngestedScenario($scenario, $user);
        $this->em->persist($request);

        // Attach to the conversation unless a live workstation recording is currently active on it.
        $currentReq = $conversation->getTrainingRequest();
        if ($currentReq === null || $currentReq->getStatus()->isFinished()) {
            $conversation->attach($request);
        }

        $asset = new MediaAssetEntity(null, $size, $sha256, $durationMs, $chapters, $request);
        $uploadedPrefix = false;

        try {
            // Stream source video to S3/SeaweedFS without loading large files into RAM.
            $this->store->putFile($asset->sourceKey(), $localPath, 'video/mp4');
            $uploadedPrefix = true;

            // Relay optional OpenScreen v2 cursor sidecar (e.g. from Chrome extension capture) so
            // `media-worker` renders native OpenScreen auto-zooms, spring cursor, frame & wallpaper.
            $hasOpenScreenCursor = false;
            $cursorJson = $this->attachments?->readCursorSidecar($job->getAttachment());
            if ($cursorJson !== null && $cursorJson !== '') {
                $this->store->put($asset->cursorKey(), $cursorJson, 'application/json');
                $hasOpenScreenCursor = true;
            }

            // Extract Full-HD keyframes at each key_moment_ms (`avant_K.jpg`) + end frame (`apres_K.jpg`).
            $captured = [];
            $keyframesCount = 0;
            $rawEffects = [];
            $texts = [];
            if ($introScript !== '') {
                $texts['introduction'] = $introScript;
            }
            if ($outroScript !== '') {
                $texts['conclusion'] = $outroScript;
            }
            $keepOriginalAudioSteps = [];

            foreach ($chapters as $ch) {
                $stepNo = $ch['step'];
                $meta = $stepMetaByNo[$stepNo];
                $keyMs = (int) ($ch['click_ms'] ?? $ch['start_ms']);
                $endMs = (int) $ch['end_ms'];
                $startMs = (int) $ch['start_ms'];

                $stepCapture = [
                    'viewport' => $viewport,
                    'action' => 'gesture',
                    'label' => mb_substr($meta['title'], 0, 140),
                ];

                $beforeBytes = $this->inspector->extractSingleFrame($localPath, $keyMs, 1920);
                if ($beforeBytes !== null) {
                    $beforeName = "avant_{$stepNo}.jpg";
                    $this->store->put($asset->prefix() . 'hls/' . $beforeName, $beforeBytes, 'image/jpeg');
                    $stepCapture['before'] = $beforeName;
                    $keyframesCount++;
                }

                if ($endMs - $keyMs >= 1500) {
                    $afterMs = max($keyMs + 500, $endMs - 200);
                    $afterBytes = $this->inspector->extractSingleFrame($localPath, $afterMs, 1920);
                    if ($afterBytes !== null) {
                        $afterName = "apres_{$stepNo}.jpg";
                        $this->store->put($asset->prefix() . 'hls/' . $afterName, $afterBytes, 'image/jpeg');
                        $stepCapture['after'] = $afterName;
                        $keyframesCount++;
                    }
                }

                // Map primary annotation target [x, y] to `point` (enables magnifier zoom in GuidePages & Vision).
                $targets = $meta['annotation_targets'];
                if ($targets !== []) {
                    $primary = $targets[0];
                    $stepCapture['point'] = [$primary['x'], $primary['y']];
                }

                $captured[(string) $stepNo] = $stepCapture;

                if ($meta['narration_script'] !== '') {
                    $texts["step:{$stepNo}"] = $meta['narration_script'];
                }
                if ($meta['keep_original_audio']) {
                    $keepOriginalAudioSteps[] = $stepNo;
                }

                // Convert step annotation_targets into declarative kinetic VisualEffects (capped & deconflicted for readability).
                $stepEffects = [];
                foreach ($targets as $target) {
                    if ($hasOpenScreenCursor && $target['type'] === 'zoom') {
                        // OpenScreen already renders smooth spring camera auto-zooms from real click telemetry.
                        continue;
                    }
                    if (count($rawEffects) + count($stepEffects) >= self::MAX_EFFECTS || count($stepEffects) >= self::MAX_EFFECTS_PER_STEP) {
                        break;
                    }
                    $fx = self::targetToVisualEffect($target, $stepNo, $startMs, $endMs);
                    if ($fx !== null) {
                        $stepEffects[] = $fx;
                    }
                }
                foreach (self::deconflictStepEffects($stepEffects, max(1000, $endMs - $startMs)) as $fx) {
                    $rawEffects[] = $fx;
                }
            }

            // Add critical vigilance callouts (without overcrowding the timeline).
            $errorsAndPitfalls = is_array($structured['errors_and_pitfalls'] ?? null)
                ? array_values(array_filter($structured['errors_and_pitfalls'], 'is_array'))
                : [];
            foreach ($errorsAndPitfalls as $pitfall) {
                if (count($rawEffects) >= self::MAX_EFFECTS) {
                    break;
                }
                if (($pitfall['severity'] ?? '') !== 'critical') {
                    continue;
                }
                $atMs = max(0, min($durationMs - 500, (int) ($pitfall['at_ms'] ?? 0)));
                $stepNo = self::findStepForTime($chapters, $atMs);
                $desc = trim((string) ($pitfall['description'] ?? ''));
                $corr = trim((string) ($pitfall['correction'] ?? ''));
                if ($stepNo !== null && $desc !== '') {
                    $ch = $chapters[$stepNo - 1];
                    $rawEffects[] = [
                        'kind' => 'motion_insert',
                        'step' => $stepNo,
                        'offset_ms' => max(0, $atMs - (int) $ch['start_ms']),
                        'duration_ms' => 3200,
                        'badge' => 'Vigilance',
                        'headline' => mb_substr($desc, 0, 90),
                        'subtitle' => $corr !== '' ? mb_substr($corr, 0, 160) : null,
                    ];
                }
            }

            $validStepNumbers = array_column($chapters, 'step');
            $validatedEffects = self::validateEffectsSafely($rawEffects, $validStepNumbers);

            if ($captured !== []) {
                $asset->captured($captured);
            }

            $montageNotes = is_array($structured['montage_notes'] ?? null) ? $structured['montage_notes'] : [];
            $audioHighlights = is_array($structured['audio_highlights'] ?? null)
                ? array_values(array_filter($structured['audio_highlights'], 'is_array'))
                : [];
            $quiz = is_array($structured['quiz'] ?? null)
                ? array_values(array_filter($structured['quiz'], 'is_array'))
                : [];
            $courseQuizQuestions = self::normalizeQuizForCourse($quiz);
            $vigilanceMarkdown = self::buildVigilanceSheetMarkdown(
                $title,
                $summary,
                $audioHighlights,
                $errorsAndPitfalls,
            );

            $edits = [];
            if ($texts !== []) {
                $edits['texts'] = $texts;
            }
            if ($validatedEffects !== []) {
                $edits['visual_effects'] = $validatedEffects;
            }

            $narration = [
                'filmed' => $chapters,
                // Preserve Astra's machine/gesture-aware overlays without letting desktop-UI PostProductionDirector overwrite them.
                'postprod_director_ran' => $validatedEffects !== [],
                'video_vision' => [
                    'job_id' => (string) $job->getId(),
                    'attachment_id' => (string) $job->getAttachment()->getId(),
                    'machine_or_tool' => $application,
                    'level' => is_string($summary['level'] ?? null) ? $summary['level'] : 'beginner',
                    'prerequisites' => array_values(array_filter(array_map('strval', (array) ($summary['prerequisites'] ?? [])))),
                    'safety_equipment' => array_values(array_filter(array_map('strval', (array) ($summary['safety_equipment'] ?? [])))),
                    'recommended_audio_mode' => is_string($montageNotes['recommended_audio_mode'] ?? null)
                        ? $montageNotes['recommended_audio_mode']
                        : 'duck_original_under_voiceover',
                    'cut_suggestions' => is_array($montageNotes['cut_suggestions'] ?? null) ? array_values($montageNotes['cut_suggestions']) : [],
                    'keep_original_audio_steps' => $keepOriginalAudioSteps,
                    'audio_highlights' => $audioHighlights,
                    'errors_and_pitfalls' => $errorsAndPitfalls,
                    'quiz' => $quiz,
                    'course_quiz' => $courseQuizQuestions !== []
                        ? ['pass_percent' => 80, 'questions' => $courseQuizQuestions]
                        : null,
                    'vigilance_sheet_markdown' => $vigilanceMarkdown !== '' ? $vigilanceMarkdown : null,
                    'keyframes_count' => $keyframesCount,
                    'openscreen_cursor' => $hasOpenScreenCursor,
                ],
            ];
            if ($edits !== []) {
                $narration['edits'] = $edits;
            }

            $asset->narrate($narration);
            // Mark as PROCESSING so `media-worker` immediately builds encrypted HLS, mounts narration + overlays, and renders the guide.
            $asset->uploaded();

            $this->em->persist($asset);
            $job->linkAsset($asset->getId());
            $this->em->flush();

            return [
                'asset' => $asset,
                'request' => $request,
                'keyframes' => $keyframesCount,
                'effects' => count($validatedEffects),
            ];
        } catch (Throwable $e) {
            if ($uploadedPrefix) {
                try {
                    $this->store->deletePrefix($asset->prefix());
                } catch (Throwable) {
                    // Best-effort cleanup.
                }
            }
            $this->quotas->release($workspace, Quota::STORAGE_BYTES, $size);
            throw $e;
        }
    }

    /**
     * @param list<array<string,mixed>> $rawSteps
     * @return array{
     *     etapes:list<array<string,mixed>>,
     *     chapters:list<array{step:int,start_ms:int,end_ms:int,click_ms:int}>,
     *     meta:array<int,array{title:string,narration_script:string,keep_original_audio:bool,annotation_targets:list<array{type:string,at_ms:int,x:float,y:float,label:string}>}>
     * }
     */
    private static function normalizeSteps(array $rawSteps, int $durationMs): array
    {
        $etapes = [];
        $chapters = [];
        $meta = [];
        $count = count($rawSteps);
        $prevStart = 0;

        foreach ($rawSteps as $idx => $raw) {
            $stepNo = $idx + 1;
            $rawStart = is_numeric($raw['start_ms'] ?? null) ? (int) round((float) $raw['start_ms']) : (int) round(($idx * $durationMs) / max(1, $count));
            $rawEnd = is_numeric($raw['end_ms'] ?? null) ? (int) round((float) $raw['end_ms']) : (int) round((($idx + 1) * $durationMs) / max(1, $count));

            $startMs = max($prevStart, min(max(0, $durationMs - 100), max(0, $rawStart)));
            $endMs = max($startMs + 100, min($durationMs, $rawEnd));
            if ($endMs > $durationMs) {
                $endMs = $durationMs;
                $startMs = min($startMs, max(0, $endMs - 50));
            }

            $rawKey = is_numeric($raw['key_moment_ms'] ?? null)
                ? (int) round((float) $raw['key_moment_ms'])
                : (int) round(($startMs + $endMs) / 2);
            $keyMs = max($startMs, min($endMs, $rawKey));

            $stepTitle = trim((string) ($raw['title'] ?? '')) ?: "Étape {$stepNo}";
            $gesture = trim((string) ($raw['gesture_detail'] ?? ''));
            $visualCheck = trim((string) ($raw['visual_check'] ?? ''));
            $script = self::cleanScript((string) ($raw['narration_script'] ?? ''));
            $warnings = array_values(array_filter(array_map(
                static fn(mixed $w): string => is_string($w) ? trim($w) : '',
                is_array($raw['warnings'] ?? null) ? $raw['warnings'] : [],
            ), static fn(string $w): bool => $w !== ''));

            $audioCues = [];
            foreach (is_array($raw['audio_cues'] ?? null) ? $raw['audio_cues'] : [] as $cue) {
                if (!is_array($cue)) {
                    continue;
                }
                $sound = trim((string) ($cue['sound'] ?? ''));
                if ($sound === '') {
                    continue;
                }
                $audioCues[] = [
                    'at_ms' => max(0, min($durationMs, (int) ($cue['at_ms'] ?? $keyMs))),
                    'sound' => mb_substr($sound, 0, 140),
                    'meaning' => mb_substr(trim((string) ($cue['meaning'] ?? '')), 0, 200),
                ];
            }

            $targets = [];
            foreach (is_array($raw['annotation_targets'] ?? null) ? $raw['annotation_targets'] : [] as $t) {
                if (!is_array($t) || !is_numeric($t['x'] ?? null) || !is_numeric($t['y'] ?? null)) {
                    continue;
                }
                $type = strtolower(trim((string) ($t['type'] ?? 'callout')));
                if (!in_array($type, ['arrow', 'callout', 'spotlight', 'zoom', 'blur'], true)) {
                    continue;
                }
                $x = round(max(0.02, min(0.98, (float) $t['x'])), 4);
                $y = round(max(0.02, min(0.98, (float) $t['y'])), 4);
                $atMs = is_numeric($t['at_ms'] ?? null) ? (int) round((float) $t['at_ms']) : $keyMs;
                $targets[] = [
                    'type' => $type,
                    'at_ms' => max($startMs, min($endMs, $atMs)),
                    'x' => $x,
                    'y' => $y,
                    'label' => mb_substr(trim((string) ($t['label'] ?? $stepTitle)), 0, 90),
                ];
            }

            $etapes[] = [
                'action' => 'gesture',
                'titre' => mb_substr($stepTitle, 0, 140),
                'cible' => mb_substr($stepTitle, 0, 140),
                'attendu' => mb_substr($visualCheck !== '' ? $visualCheck : $gesture, 0, 400),
                'commentaire' => $script,
                'geste' => mb_substr($gesture, 0, 500),
                'vigilance' => $warnings,
                'reperes_sonores' => $audioCues,
            ];

            $chapters[] = [
                'step' => $stepNo,
                'start_ms' => $startMs,
                'end_ms' => $endMs,
                'click_ms' => $keyMs,
            ];

            $meta[$stepNo] = [
                'title' => $stepTitle,
                'narration_script' => $script,
                'keep_original_audio' => ($raw['keep_original_audio'] ?? false) === true,
                'annotation_targets' => $targets,
            ];

            $prevStart = $startMs;
        }

        return ['etapes' => $etapes, 'chapters' => $chapters, 'meta' => $meta];
    }

    /**
     * Converts a single Astra `annotation_target` into a valid `VisualEffects` candidate.
     *
     * @param array{type:string,at_ms:int,x:float,y:float,label:string} $target
     * @return array<string,mixed>|null
     */
    private static function targetToVisualEffect(array $target, int $stepNo, int $startMs, int $endMs): ?array
    {
        $stepDur = max(600, $endMs - $startMs);
        $offsetMs = max(0, min(max(0, $stepDur - 600), $target['at_ms'] - $startMs));
        $durMs = min(3200, max(1200, $stepDur - $offsetMs));
        $x = $target['x'];
        $y = $target['y'];
        $label = trim($target['label']);

        return match ($target['type']) {
            'arrow' => [
                'kind' => 'arrow',
                'step' => $stepNo,
                'offset_ms' => $offsetMs,
                'duration_ms' => $durMs,
                // Place tail toward frame center so the arrow never clips outside the viewport.
                'from' => [
                    round(max(0.05, min(0.95, $x + ($x > 0.5 ? -0.14 : 0.14))), 4),
                    round(max(0.05, min(0.95, $y + ($y > 0.5 ? -0.14 : 0.14))), 4),
                ],
                'to' => [$x, $y],
                'curved' => true,
                'label' => $label !== '' ? mb_substr($label, 0, 80) : null,
            ],
            'callout' => [
                'kind' => 'callout',
                'step' => $stepNo,
                'offset_ms' => $offsetMs,
                'duration_ms' => $durMs,
                'x' => $x,
                'y' => $y,
                'title' => $label !== '' ? mb_substr($label, 0, 90) : "Étape {$stepNo}",
                'badge' => "Étape {$stepNo}",
                'anchor' => $y < 0.28 ? 'bottom' : 'top',
            ],
            'spotlight' => [
                'kind' => 'spotlight',
                'step' => $stepNo,
                'offset_ms' => $offsetMs,
                'duration_ms' => $durMs,
                'box' => [
                    round(max(0.01, min(0.76, $x - 0.11)), 4),
                    round(max(0.01, min(0.76, $y - 0.11)), 4),
                    0.22,
                    0.22,
                ],
                'dim' => 0.46,
                'radius' => 14,
                'label' => $label !== '' ? mb_substr($label, 0, 80) : null,
            ],
            'zoom' => [
                'kind' => 'zoom',
                'step' => $stepNo,
                'offset_ms' => $offsetMs,
                'duration_ms' => $durMs,
                'x' => $x,
                'y' => $y,
                'scale' => 1.55,
            ],
            'blur' => [
                'kind' => 'blur',
                'step' => $stepNo,
                'offset_ms' => $offsetMs,
                'duration_ms' => $durMs,
                'box' => [
                    round(max(0.01, min(0.78, $x - 0.10)), 4),
                    round(max(0.01, min(0.86, $y - 0.06)), 4),
                    0.20,
                    0.12,
                ],
                'style' => 'blur',
            ],
            default => null,
        };
    }

    /**
     * Prevents simultaneous visual annotations (`spotlight`, `arrow`, `callout`, `blur`) inside the
     * same step from overlapping on the same screen area: staggers them sequentially when the step
     * has enough room, or drops redundant colliding secondary annotations on very short clips.
     *
     * @param list<array<string,mixed>> $effects
     * @return list<array<string,mixed>>
     */
    public static function deconflictStepEffects(array $effects, int $stepDurationMs): array
    {
        if (count($effects) <= 1) {
            return $effects;
        }

        $minDuration = 1200;
        $gapMs = 150;
        $minSpatialDistance = 0.24;
        $kept = [];

        foreach ($effects as $fx) {
            $kind = (string) ($fx['kind'] ?? '');
            // Camera zoom never draws a label/box that collides visually with annotations.
            if ($kind === 'zoom') {
                $kept[] = $fx;
                continue;
            }

            $center = self::effectCenter($fx);
            $offset = max(0, (int) ($fx['offset_ms'] ?? 0));
            $duration = max($minDuration, (int) ($fx['duration_ms'] ?? 2200));

            $collidingIndex = null;
            foreach ($kept as $idx => $prev) {
                if (($prev['kind'] ?? '') === 'zoom') {
                    continue;
                }
                $prevOffset = max(0, (int) ($prev['offset_ms'] ?? 0));
                $prevEnd = $prevOffset + max($minDuration, (int) ($prev['duration_ms'] ?? 2200));
                $timeOverlaps = $offset < $prevEnd && ($offset + $duration) > $prevOffset;
                if (!$timeOverlaps) {
                    continue;
                }

                $prevCenter = self::effectCenter($prev);
                $dist = hypot($center[0] - $prevCenter[0], $center[1] - $prevCenter[1]);
                if ($dist < $minSpatialDistance || $stepDurationMs < 3000) {
                    $collidingIndex = $idx;
                    break;
                }
            }

            if ($collidingIndex === null) {
                $kept[] = $fx;
                continue;
            }

            // Try staggering sequentially if the step is long enough to display both cleanly.
            $prev = $kept[$collidingIndex];
            $prevOffset = max(0, (int) ($prev['offset_ms'] ?? 0));
            $prevDuration = max($minDuration, (int) ($prev['duration_ms'] ?? 2200));
            $availableAfterPrevStart = $stepDurationMs - $prevOffset;
            if ($availableAfterPrevStart < ($minDuration * 2 + $gapMs)) {
                // Step too short for two sequential annotations: keep only the primary one.
                continue;
            }

            $slotDuration = min($prevDuration, (int) floor(($availableAfterPrevStart - $gapMs) / 2));
            $slotDuration = max($minDuration, $slotDuration);
            $kept[$collidingIndex]['duration_ms'] = $slotDuration;

            $nextOffset = $prevOffset + $slotDuration + $gapMs;
            $nextDuration = min($duration, $stepDurationMs - $nextOffset);
            if ($nextDuration < $minDuration) {
                continue;
            }

            $fx['offset_ms'] = $nextOffset;
            $fx['duration_ms'] = $nextDuration;
            $kept[] = $fx;
        }

        return $kept;
    }

    /**
     * @param array<string,mixed> $fx
     * @return array{0: float, 1: float}
     */
    private static function effectCenter(array $fx): array
    {
        $kind = (string) ($fx['kind'] ?? '');
        if ($kind === 'arrow' && is_array($fx['to'] ?? null) && count($fx['to']) >= 2) {
            return [(float) $fx['to'][0], (float) $fx['to'][1]];
        }
        if (($kind === 'spotlight' || $kind === 'blur') && is_array($fx['box'] ?? null) && count($fx['box']) >= 4) {
            return [
                (float) $fx['box'][0] + ((float) $fx['box'][2] / 2.0),
                (float) $fx['box'][1] + ((float) $fx['box'][3] / 2.0),
            ];
        }

        return [(float) ($fx['x'] ?? 0.5), (float) ($fx['y'] ?? 0.5)];
    }

    /**
     * Validates visual effect candidates one by one so a single bad coordinate never discards the rest.
     *
     * @param list<array<string,mixed>> $candidates
     * @param list<int> $validSteps
     * @return list<array<string,mixed>>
     */
    private static function validateEffectsSafely(array $candidates, array $validSteps): array
    {
        $valid = [];
        foreach ($candidates as $item) {
            $cleaned = array_filter($item, static fn(mixed $v): bool => $v !== null);
            try {
                $parsed = VisualEffects::read([$cleaned], $validSteps);
                if ($parsed !== []) {
                    $valid[] = $parsed[0];
                }
            } catch (InvalidArgumentException) {
                // Skip invalid single item cleanly.
            }
        }

        return $valid;
    }

    /** @param list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}> $chapters */
    private static function findStepForTime(array $chapters, int $atMs): ?int
    {
        foreach ($chapters as $ch) {
            if ($atMs >= $ch['start_ms'] && $atMs <= $ch['end_ms']) {
                return $ch['step'];
            }
        }

        return $chapters[0]['step'] ?? null;
    }

    /** @return array{0:int,1:int} */
    private static function parseViewport(?string $size): array
    {
        if ($size !== null && preg_match('/\A(\d{2,5})x(\d{2,5})\z/i', trim($size), $m) === 1) {
            return [max(160, min(7680, (int) $m[1])), max(120, min(4320, (int) $m[2]))];
        }

        return [1280, 720];
    }

    private static function cleanScript(string $text): string
    {
        $clean = trim((string) preg_replace("/\s+/u", ' ', $text));

        return mb_substr($clean, 0, 1000);
    }

    /**
     * Converts Astra's structured `quiz` items into 100% `QuizQuestionEntity`-valid payloads
     * directly consumable by `build_course` (including boolean answers for `true_false`).
     *
     * @param list<array<string,mixed>> $rawQuiz
     * @return list<array<string,mixed>>
     */
    public static function normalizeQuizForCourse(array $rawQuiz): array
    {
        $questions = [];
        foreach (array_slice($rawQuiz, 0, 20) as $q) {
            $type = strtolower(trim((string) ($q['type'] ?? 'single')));
            if (!in_array($type, ['single', 'multiple', 'true_false'], true)) {
                $type = 'single';
            }
            $prompt = mb_substr(trim((string) ($q['prompt'] ?? '')), 0, 1000);
            if ($prompt === '') {
                continue;
            }
            $explanation = mb_substr(trim((string) ($q['explanation'] ?? '')), 0, 2000);
            $rawChoices = is_array($q['choices'] ?? null) ? array_values($q['choices']) : [];
            $rawAnswers = is_array($q['answers'] ?? null) ? array_values($q['answers']) : [];

            if ($type === 'true_false') {
                $boolVal = true;
                $first = $rawAnswers[0] ?? null;
                if (is_bool($first)) {
                    $boolVal = $first;
                } elseif (is_int($first) || is_numeric($first)) {
                    $idx = (int) $first;
                    $picked = mb_strtolower(trim((string) ($rawChoices[$idx] ?? '')));
                    if ($picked !== '' && preg_match('/\b(faux|false|non|no)\b/u', $picked) === 1) {
                        $boolVal = false;
                    } elseif ($picked !== '' && preg_match('/\b(vrai|true|oui|yes)\b/u', $picked) === 1) {
                        $boolVal = true;
                    } else {
                        $boolVal = $idx === 0;
                    }
                }
                $questions[] = [
                    'type' => 'true_false',
                    'prompt' => $prompt,
                    'choices' => [],
                    'answers' => [$boolVal],
                    'explanation' => $explanation,
                ];
                continue;
            }

            $choices = [];
            foreach (array_slice($rawChoices, 0, 8) as $c) {
                $text = mb_substr(trim(is_scalar($c) ? (string) $c : ''), 0, 300);
                if ($text !== '') {
                    $choices[] = $text;
                }
            }
            if (count($choices) < 2) {
                continue;
            }

            $validAnswers = [];
            foreach ($rawAnswers as $a) {
                if (is_int($a) || (is_numeric($a) && (string) (int) $a === trim((string) $a))) {
                    $idx = (int) $a;
                    if (isset($choices[$idx])) {
                        $validAnswers[$idx] = $idx;
                    }
                }
            }
            sort($validAnswers);
            if ($validAnswers === []) {
                $validAnswers = [0];
            }
            if ($type === 'single') {
                $validAnswers = [$validAnswers[0]];
            }

            $questions[] = [
                'type' => $type,
                'prompt' => $prompt,
                'choices' => $choices,
                'answers' => array_values($validAnswers),
                'explanation' => $explanation,
            ];
        }

        return $questions;
    }

    /**
     * Builds a concise Markdown vigilance & audio-cues sheet ready to attach as a `text` lesson in `build_course`.
     *
     * @param array<string,mixed> $summary
     * @param list<array<string,mixed>> $audioHighlights
     * @param list<array<string,mixed>> $errorsAndPitfalls
     */
    private static function buildVigilanceSheetMarkdown(
        string $title,
        array $summary,
        array $audioHighlights,
        array $errorsAndPitfalls,
    ): string {
        $lines = ["# Points clés & vigilance — {$title}", ''];
        $prereqs = array_values(array_filter(array_map('strval', (array) ($summary['prerequisites'] ?? []))));
        $ppe = array_values(array_filter(array_map('strval', (array) ($summary['safety_equipment'] ?? []))));

        if ($prereqs !== []) {
            $lines[] = '## Prérequis';
            foreach ($prereqs as $p) {
                $lines[] = "- {$p}";
            }
            $lines[] = '';
        }
        if ($ppe !== []) {
            $lines[] = '## Équipements de sécurité (EPI)';
            foreach ($ppe as $e) {
                $lines[] = "- {$e}";
            }
            $lines[] = '';
        }
        if ($audioHighlights !== []) {
            $lines[] = '## Repères sonores à reconnaître';
            foreach ($audioHighlights as $a) {
                $desc = trim((string) ($a['description'] ?? ''));
                $imp = trim((string) ($a['pedagogical_importance'] ?? ''));
                if ($desc === '') {
                    continue;
                }
                $at = \Ai\Application\VideoVision\VideoVisionPrompts::msToClock((int) ($a['at_ms'] ?? 0));
                $lines[] = "- **{$at}** — {$desc}" . ($imp !== '' ? " : {$imp}" : '');
            }
            $lines[] = '';
        }
        if ($errorsAndPitfalls !== []) {
            $lines[] = '## Erreurs à éviter et points de vigilance';
            foreach ($errorsAndPitfalls as $err) {
                $desc = trim((string) ($err['description'] ?? ''));
                $corr = trim((string) ($err['correction'] ?? ''));
                if ($desc === '') {
                    continue;
                }
                $sev = match ($err['severity'] ?? 'warning') {
                    'critical' => 'Critique',
                    'tip' => 'Astuce',
                    default => 'Attention',
                };
                $lines[] = "- **[{$sev}]** {$desc}" . ($corr !== '' ? " → *Correction : {$corr}*" : '');
            }
            $lines[] = '';
        }

        return count($lines) > 2 ? trim(implode("\n", $lines)) : '';
    }
}

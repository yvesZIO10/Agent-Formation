<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\SimulationAttemptEntity;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;

/**
 * Lot 13, PR 13.2: DemoBox Mirror Niveau 1 interactive simulation service.
 *
 * - Builds/loads canonical simulation manifests from Windows or Cloud Capture `MediaAssetEntity`.
 * - Serves before-action frames via workspace-scoped proxy URLs (never exposes raw S3 keys).
 * - Evaluates learner attempts strictly server-side (never trusts client-submitted scores/passed).
 * - Integrates with `Catalogue` completion, `Certificates`, and `XapiConnector`.
 */
final class Simulations
{
    public function __construct(
        private EntityManagerInterface $em,
        private SimulationBuilder $builder,
        private MediaStore $store,
        private PlanEntitlements $entitlements,
        private XapiConnector $xapi,
    ) {
    }

    /** Whether the learner has passed this simulation lesson in Evaluation mode. */
    public function passed(LessonEntity $lesson, UserEntity $user): bool
    {
        $found = $this->em->getRepository(SimulationAttemptEntity::class)->findOneBy([
            'lesson' => $lesson,
            'user' => $user,
            'passed' => true,
        ]);

        return $found instanceof SimulationAttemptEntity;
    }

    /**
     * Compact learner summary embedded in `Catalogue::view()` for `SIMULATION` lessons.
     *
     * @return array{pass_percent:int,step_count:int,passed:bool,best_score:?int,attempts_count:int,last_attempt_at:?int}
     */
    public function summaryForLearner(LessonEntity $lesson, UserEntity $user): array
    {
        $manifest = $this->resolveManifest($lesson);
        $attempts = $this->em->getRepository(SimulationAttemptEntity::class)->findBy(
            ['lesson' => $lesson, 'user' => $user],
            ['completedAt' => 'DESC'],
            50,
        );

        $passed = false;
        $best = null;
        $lastAt = null;
        foreach ($attempts as $att) {
            if ($lastAt === null) {
                $lastAt = $att->getCompletedAt()->getTimestamp();
            }
            if ($att->getMode() === SimulationAttemptEntity::MODE_EVALUATION) {
                $best = $best === null ? $att->getScorePercent() : max($best, $att->getScorePercent());
            }
            if ($att->isPassed()) {
                $passed = true;
            }
        }

        return [
            'pass_percent' => $lesson->getSimulationPassPercent(),
            'step_count' => is_array($manifest['steps'] ?? null) ? count($manifest['steps']) : 0,
            'passed' => $passed,
            'best_score' => $best,
            'attempts_count' => count($attempts),
            'last_attempt_at' => $lastAt,
        ];
    }

    /**
     * Full Mirror N1 payload for the React player (`GET .../simulation`).
     * Replaces raw `before_image_key` with workspace-scoped authenticated frame proxy URLs.
     *
     * @return array<string,mixed>
     */
    public function viewForLearner(CourseEntity $course, LessonEntity $lesson, UserEntity $user): array
    {
        if ($lesson->getType() !== LessonEntity::SIMULATION) {
            throw new InvalidArgumentException('Cette leçon n’est pas une simulation interactive.');
        }

        $workspace = $course->getWorkspace();
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_MIRROR_N1);

        $manifest = $this->resolveManifest($lesson);
        $wsId = (string) $workspace->getId();
        $courseId = (string) $course->getId();
        $lessonId = (string) $lesson->getId();

        $steps = [];
        foreach (is_array($manifest['steps'] ?? null) ? $manifest['steps'] : [] as $idx => $step) {
            if (!is_array($step)) {
                continue;
            }
            $hasImage = is_string($step['before_image_key'] ?? null) && trim($step['before_image_key']) !== '';
            $steps[] = [
                'step_index' => $idx,
                'step_number' => (int) ($step['step_number'] ?? ($idx + 1)),
                'action' => is_string($step['action'] ?? null) ? $step['action'] : 'click',
                'instruction' => ProviderNames::hide(is_string($step['instruction'] ?? null) ? $step['instruction'] : "Étape " . ($idx + 1)),
                'hint' => is_string($step['hint'] ?? null) && $step['hint'] !== '' ? ProviderNames::hide($step['hint']) : null,
                'image_url' => $hasImage
                    ? "/api/workspaces/{$wsId}/catalogue/{$courseId}/lessons/{$lessonId}/simulation-frame/{$idx}"
                    : null,
                'hotspot_rect' => is_array($step['hotspot_rect'] ?? null) ? $step['hotspot_rect'] : null,
                'norm_rect' => is_array($step['norm_rect'] ?? null) ? $step['norm_rect'] : null,
                'expected_input' => is_string($step['expected_input'] ?? null) ? $step['expected_input'] : null,
                'expected_selector' => is_string($step['expected_selector'] ?? null) && trim($step['expected_selector']) !== '' ? trim($step['expected_selector']) : null,
                'expected_url_contains' => is_string($step['expected_url_contains'] ?? null) && trim($step['expected_url_contains']) !== '' ? trim($step['expected_url_contains']) : null,
                'interactive' => (bool) ($step['interactive'] ?? false),
            ];
        }

        $targetUrl = $lesson->getVideo()?->getTrainingRequest()->getUrl();
        $hasValidTargetUrl = is_string($targetUrl) && trim($targetUrl) !== '';
        $mirrorN2Available = $hasValidTargetUrl
            && $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_MIRROR_N2);

        return [
            'lesson_id' => $lessonId,
            'title' => ProviderNames::hide($lesson->getTitle()),
            'source' => is_string($manifest['source'] ?? null) ? $manifest['source'] : 'workstation',
            'viewport' => is_array($manifest['viewport'] ?? null) ? $manifest['viewport'] : ['width' => 1280, 'height' => 720],
            'pass_percent' => $lesson->getSimulationPassPercent(),
            'step_count' => count($steps),
            'steps' => $steps,
            'summary' => $this->summaryForLearner($lesson, $user),
            'mirror_n2_available' => $mirrorN2Available,
            'mirror_n2_max_seconds' => \Learning\Domain\Entities\MirrorSandboxSessionEntity::MAX_DURATION_SECONDS,
        ];
    }

    /**
     * Streams a step's `before_image_key` JPEG for an authorized learner/creator in the workspace.
     *
     * @return array{body:\Psr\Http\Message\StreamInterface,length:int}|null
     */
    public function streamFrame(LessonEntity $lesson, int $stepIndex): ?array
    {
        if ($lesson->getType() !== LessonEntity::SIMULATION || $stepIndex < 0) {
            return null;
        }
        $this->entitlements->assertEnabled($lesson->getWorkspace(), PlanEntitlements::FEATURE_MIRROR_N1);
        $manifest = $this->resolveManifest($lesson);
        $step = $manifest['steps'][$stepIndex] ?? null;
        if (!is_array($step) || !is_string($step['before_image_key'] ?? null) || trim($step['before_image_key']) === '') {
            return null;
        }
        $key = trim($step['before_image_key']);
        // Strict workspace prefix containment check before reading from S3/R2.
        $expectedPrefix = 'media/' . $lesson->getWorkspace()->getId()->getValue()->toString() . '/';
        if (!str_starts_with($key, $expectedPrefix)) {
            return null;
        }

        $streamed = $this->store->stream($key);
        if ($streamed === null) {
            return null;
        }

        return ['body' => $streamed['body'], 'length' => $streamed['length']];
    }

    /**
     * Server-side evaluation of a Mirror N1 attempt (`guided` or `evaluation`).
     * Never trusts client-submitted `score` or `passed` flags.
     *
     * @param list<array<string,mixed>> $stepResults
     * @return array<string,mixed>
     */
    public function submitAttempt(
        CourseEntity $course,
        LessonEntity $lesson,
        UserEntity $user,
        string $mode,
        array $stepResults,
    ): array {
        if ($lesson->getType() !== LessonEntity::SIMULATION) {
            throw new InvalidArgumentException('Cette leçon n’est pas une simulation interactive.');
        }

        $workspace = $course->getWorkspace();
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_MIRROR_N1);

        $cleanMode = strtolower(trim($mode)) === SimulationAttemptEntity::MODE_GUIDED
            ? SimulationAttemptEntity::MODE_GUIDED
            : SimulationAttemptEntity::MODE_EVALUATION;

        $manifest = $this->resolveManifest($lesson);
        $manifestSteps = is_array($manifest['steps'] ?? null) ? $manifest['steps'] : [];
        $totalSteps = count($manifestSteps);

        $resultsByIndex = [];
        foreach ($stepResults as $idx => $res) {
            if (!is_array($res)) {
                continue;
            }
            $stepIdx = isset($res['step_index']) && is_numeric($res['step_index']) ? (int) $res['step_index'] : $idx;
            $resultsByIndex[$stepIdx] = $res;
        }

        $stepsCorrect = 0;
        $totalMistakes = 0;
        $totalHints = 0;
        $scoreAccumulator = 0.0;

        foreach ($manifestSteps as $idx => $mStep) {
            if (!is_array($mStep)) {
                continue;
            }
            $res = $resultsByIndex[$idx] ?? [];
            $mistakes = max(0, min(50, (int) ($res['mistakes'] ?? 0)));
            $hintUsed = (bool) ($res['hint_used'] ?? false);
            $totalMistakes += $mistakes;
            if ($hintUsed) {
                $totalHints++;
            }

            $expectedInput = is_string($mStep['expected_input'] ?? null) && trim($mStep['expected_input']) !== ''
                ? trim($mStep['expected_input'])
                : null;
            $hasHotspot = is_array($mStep['norm_rect'] ?? null);

            // Non-interactive step (e.g. redacted password field): never blocks the learner.
            if ($expectedInput === null && !$hasHotspot) {
                $stepsCorrect++;
                $scoreAccumulator += 1.0;
                continue;
            }

            $stepPassed = false;
            if ($expectedInput !== null) {
                $typed = is_string($res['typed_value'] ?? null) ? trim($res['typed_value']) : '';
                $stepPassed = mb_strtolower($typed) === mb_strtolower($expectedInput);
            } else {
                // Click hotspot step: when a before-action capture exists, normalized click coordinates
                // inside `norm_rect +/- 1.5%` are REQUIRED (cannot bypass via `completed: true`).
                $hasCapture = is_string($mStep['before_image_key'] ?? null) && trim($mStep['before_image_key']) !== '';
                if (isset($res['click_nx'], $res['click_ny']) && is_numeric($res['click_nx']) && is_numeric($res['click_ny'])) {
                    $nr = $mStep['norm_rect'];
                    $nx = (float) $res['click_nx'];
                    $ny = (float) $res['click_ny'];
                    // Slight ergonomic tolerance (+/- 1.5% of viewport) around hotspot edges.
                    $pad = 0.015;
                    $stepPassed = $nx >= ((float) $nr['x'] - $pad)
                        && $nx <= ((float) $nr['x'] + (float) $nr['w'] + $pad)
                        && $ny >= ((float) $nr['y'] - $pad)
                        && $ny <= ((float) $nr['y'] + (float) $nr['h'] + $pad);
                } elseif (!$hasCapture) {
                    $stepPassed = (bool) ($res['completed'] ?? false);
                } else {
                    $stepPassed = false;
                }
            }

            if ($stepPassed) {
                $stepsCorrect++;
                // Deduct gentle penalty per mistake (15%) and per hint (10%) in evaluation mode, floored at 0.35 if solved.
                $stepScore = $cleanMode === SimulationAttemptEntity::MODE_EVALUATION
                    ? max(0.35, 1.0 - ($mistakes * 0.15) - ($hintUsed ? 0.10 : 0.0))
                    : 1.0;
                $scoreAccumulator += $stepScore;
            }
        }

        $scorePercent = $totalSteps > 0 ? (int) round(($scoreAccumulator / $totalSteps) * 100) : 100;
        $passPercent = $lesson->getSimulationPassPercent();
        $passed = $cleanMode === SimulationAttemptEntity::MODE_EVALUATION && $scorePercent >= $passPercent;

        $attempt = new SimulationAttemptEntity(
            $lesson,
            $user,
            $cleanMode,
            $totalSteps,
            $stepsCorrect,
            $totalMistakes,
            $totalHints,
            $scorePercent,
            $passed,
        );
        $this->em->persist($attempt);
        $this->em->flush();

        if ($cleanMode === SimulationAttemptEntity::MODE_EVALUATION) {
            $this->xapi->recordSimulationCompleted($course, $lesson, $user, $scorePercent, $passed);
        }

        return [
            'attempt_id' => (string) $attempt->getId(),
            'mode' => $cleanMode,
            'steps_total' => $totalSteps,
            'steps_correct' => $stepsCorrect,
            'mistakes' => $totalMistakes,
            'hints_used' => $totalHints,
            'score_percent' => $scorePercent,
            'pass_percent' => $passPercent,
            'passed' => $passed,
            'completed_at' => $attempt->getCompletedAt()->getTimestamp(),
            'summary' => $this->summaryForLearner($lesson, $user),
        ];
    }

    /** @return array<string,mixed> */
    private function resolveManifest(LessonEntity $lesson): array
    {
        $asset = $lesson->getVideo();
        if (!$asset instanceof MediaAssetEntity) {
            return ['version' => 1, 'source' => 'workstation', 'viewport' => ['width' => 1280, 'height' => 720], 'steps' => []];
        }
        $manifest = $asset->getSimulationManifest();
        if (is_array($manifest) && is_array($manifest['steps'] ?? null)) {
            return $manifest;
        }
        $built = $this->builder->buildForAsset($asset);
        $this->em->flush();

        return $built;
    }
}

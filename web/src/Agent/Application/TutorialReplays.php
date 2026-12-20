<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\TutorialReplayEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Infrastructure\MediaStore;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\SimulationBuilder;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\EnrollmentEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\SoftwareEntity;
use Learning\Domain\Entities\TutorialEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Orchestrates Lot 8 chapter-level software update checks and selective replays:
 * detects which chapters changed when a software evolves, queues selective chapter
 * re-recording on the workstation, and protects published courses until validation.
 */
final class TutorialReplays
{
    /** Visual change score above which an otherwise "unchanged" step is flagged for re-recording. */
    public const VISUAL_CHANGE_THRESHOLD = 0.15;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaAssets $media,
        private MediaPlayback $playback,
        private MediaStore $store,
        private Notifications $notifications,
        private SecurityAuditTrail $audit,
        private ?SimulationBuilder $simulationBuilder = null,
    ) {
    }

    /**
     * Queue a dry check on the workstation to detect which chapters of a filmed tutorial changed.
     */
    public function startCheck(
        TrainingRequestEntity $request,
        UserEntity $user,
        ?string $targetVersion = null,
    ): TutorialReplayEntity {
        $base = $this->requireFilmedAsset($request);
        $this->assertNoActiveReplay($request);
        if (!$request->queueReplayCheck()) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Ce tutoriel est déjà en cours de traitement sur un poste.',
            );
        }

        $version = $this->resolveTargetVersion($request, $targetVersion);
        $replay = new TutorialReplayEntity(
            $request,
            $base,
            $user,
            $version,
            TutorialReplayEntity::STATUS_CHECK_QUEUED,
        );
        $this->em->persist($replay);
        $this->em->flush();

        $this->journal('agent.replay.check_queued', $user, $replay, [
            'target_version' => $version,
            'base_asset_id' => (string) $base->getId(),
        ]);

        return $replay;
    }

    /**
     * Queue selective re-recording directly for a known list of 1-based step numbers.
     *
     * @param list<int> $steps
     */
    public function startChapters(
        TrainingRequestEntity $request,
        UserEntity $user,
        array $steps,
        ?string $targetVersion = null,
    ): TutorialReplayEntity {
        $base = $this->requireFilmedAsset($request);
        $this->assertNoActiveReplay($request);

        $totalSteps = $this->totalStepsOf($base);
        $cleanSteps = $this->normalizeSteps($steps, $totalSteps);
        if ($cleanSteps === []) {
            throw new InvalidArgumentException('Sélectionnez au moins un chapitre à refilmer.');
        }

        if (!$request->queueReplayChapters()) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Ce tutoriel est déjà en cours de traitement sur un poste.',
            );
        }

        $diffs = [];
        for ($i = 1; $i <= $totalSteps; $i++) {
            $selected = in_array($i, $cleanSteps, true);
            $diffs[] = [
                'step' => $i,
                'status' => $selected ? TutorialReplayEntity::DIFF_MANUAL : TutorialReplayEntity::DIFF_UNCHANGED,
                'change_score' => null,
                'reason' => $selected ? 'Sélectionné pour ré-enregistrement' : null,
            ];
        }

        $version = $this->resolveTargetVersion($request, $targetVersion);
        $replay = new TutorialReplayEntity(
            $request,
            $base,
            $user,
            $version,
            TutorialReplayEntity::STATUS_RECORDING_QUEUED,
            $cleanSteps,
            $diffs,
        );
        $this->em->persist($replay);
        $this->em->flush();

        $this->journal('agent.replay.chapters_queued', $user, $replay, [
            'target_version' => $version,
            'changed_steps' => $cleanSteps,
        ]);

        return $replay;
    }

    /**
     * Queue a dry check for every non-archived filmed tutorial associated with a software
     * whose latest published video is behind the target version and idle.
     *
     * @return list<TutorialReplayEntity>
     */
    public function startForSoftware(
        SoftwareEntity $software,
        UserEntity $user,
        ?string $targetVersion = null,
    ): array {
        $version = $targetVersion !== null && trim($targetVersion) !== ''
            ? mb_substr(trim($targetVersion), 0, 64)
            : $software->getVersion();

        $tutorials = $this->em->getRepository(TutorialEntity::class)->findBy([
            'software' => $software,
            'archivedAt' => null,
        ]);

        $started = [];
        foreach ($tutorials as $tutorial) {
            $request = $tutorial->getTrainingRequest();
            if ($request->getStatus() !== TrainingRequestStatus::COMPLETED) {
                continue;
            }
            $base = $this->media->latestReady($request);
            if ($base === null || $base->is2d()) {
                continue;
            }
            if ($version !== null && $base->getSoftwareVersion() === $version) {
                continue;
            }
            if ($this->activeFor($request) !== null) {
                continue;
            }
            $started[] = $this->startCheck($request, $user, $version);
        }

        return $started;
    }

    /**
     * Record the per-step comparison sent by the workstation during a `replay_check` run.
     *
     * @param array<mixed> $steps
     */
    public function recordDiff(
        AgentRunEntity $run,
        ?string $detectedVersion,
        array $steps,
    ): TutorialReplayEntity {
        if ($run->getKind() !== AgentRunKind::REPLAY_CHECK || !$run->isRunning()) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Cette exécution ne correspond pas à une vérification en cours.',
            );
        }

        $replay = $this->activeFor($run->getTrainingRequest());
        if ($replay === null || !in_array($replay->getStatus(), [TutorialReplayEntity::STATUS_CHECKING, TutorialReplayEntity::STATUS_CHECK_QUEUED], true)) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Aucune vérification active pour cette demande.',
            );
        }

        $totalSteps = $this->totalStepsOf($replay->getBaseAsset());
        if (!array_is_list($steps) || count($steps) > max($totalSteps, 1) * 2) {
            throw new InvalidArgumentException('La liste des étapes comparées est invalide.');
        }

        $allowedStatuses = [
            TutorialReplayEntity::DIFF_UNCHANGED,
            TutorialReplayEntity::DIFF_VISUAL_CHANGE,
            TutorialReplayEntity::DIFF_BROKEN,
        ];

        $byStep = [];
        foreach ($steps as $entry) {
            if (!is_array($entry) || !is_int($entry['step'] ?? null)) {
                throw new InvalidArgumentException('Chaque entrée de comparaison doit indiquer un numéro de chapitre entier.');
            }
            $stepNum = $entry['step'];
            if ($stepNum < 1 || ($totalSteps > 0 && $stepNum > $totalSteps)) {
                throw new InvalidArgumentException("Numéro de chapitre invalide : {$stepNum}.");
            }
            $status = $entry['status'] ?? null;
            if (!is_string($status) || !in_array($status, $allowedStatuses, true)) {
                throw new InvalidArgumentException("Statut d'étape invalide pour le chapitre {$stepNum}.");
            }
            $score = null;
            if (array_key_exists('change_score', $entry) && $entry['change_score'] !== null) {
                if (!is_numeric($entry['change_score']) || (float) $entry['change_score'] < 0.0 || (float) $entry['change_score'] > 1.0) {
                    throw new InvalidArgumentException("Score d'écart invalide pour le chapitre {$stepNum} (attendu entre 0 et 1).");
                }
                $score = round((float) $entry['change_score'], 4);
            }
            if ($status === TutorialReplayEntity::DIFF_UNCHANGED && $score !== null && $score >= self::VISUAL_CHANGE_THRESHOLD) {
                $status = TutorialReplayEntity::DIFF_VISUAL_CHANGE;
            }
            $reason = null;
            if (isset($entry['reason']) && is_string($entry['reason']) && trim($entry['reason']) !== '') {
                $reason = mb_substr(trim($entry['reason']), 0, 500);
            }

            $item = [
                'step' => $stepNum,
                'status' => $status,
                'change_score' => $score,
                'reason' => $reason,
            ];
            foreach (['before_capture', 'after_capture'] as $capField) {
                if (isset($entry[$capField]) && is_string($entry[$capField]) && preg_match(MediaJobs::FILE_NAME, $entry[$capField]) === 1) {
                    $item[$capField] = $entry[$capField];
                }
            }
            $byStep[$stepNum] = $item;
        }

        ksort($byStep, SORT_NUMERIC);
        $normalized = array_values($byStep);
        $changed = [];
        foreach ($normalized as $item) {
            if ($item['status'] !== TutorialReplayEntity::DIFF_UNCHANGED) {
                $changed[] = $item['step'];
            }
        }

        $replay->recordDiff($changed, $normalized, $detectedVersion);
        // Zero changed chapters: the published video is verified up-to-date for this software version.
        if ($changed === [] && $replay->getTargetVersion() !== null) {
            $replay->getBaseAsset()->tagSoftwareVersion($replay->getTargetVersion());
        }
        $this->em->flush();

        return $replay;
    }

    /**
     * Creator confirms which changed steps to re-record after reviewing the check diff.
     *
     * @param list<int>|null $steps
     */
    public function queueChapterRecording(
        TutorialReplayEntity $replay,
        UserEntity $user,
        ?array $steps = null,
    ): TutorialReplayEntity {
        if (!in_array($replay->getStatus(), [TutorialReplayEntity::STATUS_DIFF_READY, TutorialReplayEntity::STATUS_FAILED], true)) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Ce rejeu ne peut pas lancer un enregistrement partiel dans son état actuel.',
            );
        }

        $totalSteps = $this->totalStepsOf($replay->getBaseAsset());
        $chosen = $steps === null ? $replay->getChangedSteps() : $this->normalizeSteps($steps, $totalSteps);
        if ($chosen === []) {
            throw new InvalidArgumentException('Aucun chapitre modifié à refilmer.');
        }

        if (!$replay->getTrainingRequest()->queueReplayChapters()) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Ce tutoriel est déjà en cours de traitement sur un poste.',
            );
        }

        $replay->queueRecording($chosen);
        $this->em->flush();

        $this->journal('agent.replay.chapters_queued', $user, $replay, [
            'changed_steps' => $chosen,
        ]);

        return $replay;
    }

    /** Cancel an active replay cycle without touching published videos. */
    public function cancel(TutorialReplayEntity $replay, UserEntity $user): TutorialReplayEntity
    {
        if (!$replay->isActive()) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::FINISHED,
                'Ce cycle de mise à jour est déjà terminé.',
            );
        }
        if (in_array($replay->getStatus(), [TutorialReplayEntity::STATUS_CHECKING, TutorialReplayEntity::STATUS_RECORDING], true)) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Le poste exécute actuellement ce cycle : attendez la fin ou arrêtez sur le poste.',
            );
        }

        $replay->getTrainingRequest()->cancelReplayQueue();
        $replay->getCandidateAsset()?->rejectCandidate();
        $replay->reject($user);
        $this->em->flush();

        $this->journal('agent.replay.cancelled', $user, $replay, []);

        return $replay;
    }

    /**
     * Side-by-side Before / After comparison payload for the creator validation dialog (Lot 8, PR 3):
     * shows impacted published courses, chapter-by-chapter screenshots, change scores and video timestamps.
     *
     * @return array<string,mixed>
     */
    public function compare(TutorialReplayEntity $replay): array
    {
        $base = $replay->getBaseAsset();
        $candidate = $replay->getCandidateAsset();
        $assetForLessons = $replay->getStatus() === TutorialReplayEntity::STATUS_VALIDATED && $candidate !== null
            ? $candidate
            : $base;
        $impacted = $this->impactedCourses($assetForLessons);

        $baseChapters = $this->chapterSnapshots($base);
        $candChapters = $candidate !== null && $candidate->getStatus() === MediaAssetEntity::READY
            ? $this->chapterSnapshots($candidate)
            : [];
        $diffsByStep = [];
        foreach ($replay->getStepDiffs() as $d) {
            if (is_array($d) && isset($d['step'])) {
                $diffsByStep[(int) $d['step']] = $d;
            }
        }
        $changedSet = array_flip($replay->getChangedSteps());

        $comparisons = [];
        $allSteps = array_unique(array_merge(array_keys($baseChapters), array_keys($candChapters), array_keys($diffsByStep)));
        sort($allSteps, SORT_NUMERIC);
        foreach ($allSteps as $step) {
            $before = $baseChapters[$step] ?? null;
            $after = $candChapters[$step] ?? null;
            $diff = $diffsByStep[$step] ?? [];
            $comparisons[] = [
                'step' => $step,
                'title' => $after['title'] ?? $before['title'] ?? "Chapitre {$step}",
                'changed' => isset($changedSet[$step]),
                'status' => $diff['status'] ?? (isset($changedSet[$step]) ? TutorialReplayEntity::DIFF_MANUAL : TutorialReplayEntity::DIFF_UNCHANGED),
                'change_score' => $diff['change_score'] ?? null,
                'reason' => $diff['reason'] ?? null,
                'before_start_ms' => $before['start_ms'] ?? null,
                'before_end_ms' => $before['end_ms'] ?? null,
                'before_image_url' => $before['image_url'] ?? $before['thumbnail_url'] ?? null,
                'after_start_ms' => $after['start_ms'] ?? null,
                'after_end_ms' => $after['end_ms'] ?? null,
                'after_image_url' => $after['image_url'] ?? $after['thumbnail_url'] ?? null,
            ];
        }

        return [
            'replay' => $this->view($replay),
            'impacted_courses' => $impacted,
            'base_video' => [
                'id' => (string) $base->getId(),
                'status' => $base->getStatus(),
                'duration_ms' => $base->getDurationMs(),
                'software_version' => $base->getSoftwareVersion(),
                'chapters' => array_values($baseChapters),
            ],
            'candidate_video' => $candidate === null ? null : [
                'id' => (string) $candidate->getId(),
                'status' => $candidate->getStatus(),
                'duration_ms' => $candidate->getDurationMs(),
                'software_version' => $candidate->getSoftwareVersion(),
                'chapters' => array_values($candChapters),
            ],
            'chapter_comparisons' => $comparisons,
        ];
    }

    /**
     * Creator validates a ready candidate revision: atomically swaps every lesson using the old video
     * to the new video, archives the old video (for 1-click rollback), triggers Qdrant re-indexing on
     * touched courses, and optionally notifies enrolled learners.
     *
     * @return array<string,mixed>
     */
    public function validate(TutorialReplayEntity $replay, UserEntity $user, bool $notifyLearners = false): array
    {
        if ($replay->getStatus() !== TutorialReplayEntity::STATUS_READY_FOR_VALIDATION) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                "Cette mise à jour n'est pas encore prête à être validée.",
            );
        }
        $candidate = $replay->getCandidateAsset();
        if (!$candidate instanceof MediaAssetEntity || $candidate->getStatus() !== MediaAssetEntity::READY) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'La vidéo assemblée est encore en cours de préparation.',
            );
        }
        $base = $replay->getBaseAsset();

        /** @var array{swapped_lessons:int,courses:list<CourseEntity>} $result */
        $result = $this->em->wrapInTransaction(function () use ($replay, $base, $candidate, $user): array {
            $candidate->publishCandidate();
            if ($replay->getTargetVersion() !== null) {
                $candidate->tagSoftwareVersion($replay->getTargetVersion());
            }
            // Lot 13, PR 13.1: Copy unchanged step captures from `$base` to `$candidate` so `$candidate` is
            // 100% self-contained even if `$base` is purged later, then regenerate the Mirror N1 manifest.
            $this->copyUnchangedStepCaptures($base, $candidate);
            $this->simulationBuilder?->buildForAsset($candidate);
            $base->archiveVersion();

            $swapped = $this->swapLessonsVideo($base, $candidate);
            $replay->validate($user);
            $this->em->flush();

            return $swapped;
        });

        $this->markCoursesForReindex($result['courses']);

        $notified = 0;
        if ($notifyLearners && $result['courses'] !== []) {
            $notified = $this->notifyEnrolledLearners($result['courses'], $replay);
        }

        $courseIds = array_values(array_map(static fn(CourseEntity $c): string => (string) $c->getId(), $result['courses']));
        $this->journal('agent.replay.validated', $user, $replay, [
            'base_asset_id' => (string) $base->getId(),
            'candidate_asset_id' => (string) $candidate->getId(),
            'swapped_lessons' => $result['swapped_lessons'],
            'updated_courses' => $courseIds,
            'notified_learners' => $notified,
        ]);

        return [
            'replay' => $this->view($replay),
            'swapped_lessons' => $result['swapped_lessons'],
            'updated_courses' => $courseIds,
            'notified_learners' => $notified,
        ];
    }

    /**
     * Copies `before`/`after` step captures of unchanged chapters from `$base` to `$candidate`
     * when missing on `$candidate`, preventing 404 S3 errors on Lot 8 partial replays.
     */
    private function copyUnchangedStepCaptures(MediaAssetEntity $base, MediaAssetEntity $candidate): void
    {
        if (!$this->store->isConfigured()) {
            return;
        }
        $steps = $candidate->getSteps() ?? [];
        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }
            foreach (['before', 'after'] as $field) {
                $file = $step[$field] ?? null;
                if (!is_string($file) || trim($file) === '') {
                    continue;
                }
                $destKey = $candidate->prefix() . 'hls/' . $file;
                if ($this->store->size($destKey) !== null) {
                    continue;
                }
                $srcKey = $base->prefix() . 'hls/' . $file;
                if ($this->store->size($srcKey) === null) {
                    continue;
                }
                $bytes = $this->store->read($srcKey);
                $this->store->put($destKey, $bytes, 'image/jpeg');
            }
        }
    }

    /**
     * Creator rejects a diff or candidate revision: published videos and courses stay completely untouched.
     */
    public function reject(TutorialReplayEntity $replay, UserEntity $user, ?string $reason = null): TutorialReplayEntity
    {
        if (!in_array($replay->getStatus(), [TutorialReplayEntity::STATUS_DIFF_READY, TutorialReplayEntity::STATUS_READY_FOR_VALIDATION], true)) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Ce cycle ne peut pas être rejeté dans son état actuel.',
            );
        }
        $replay->getCandidateAsset()?->rejectCandidate();
        $replay->reject($user);
        $this->em->flush();

        $this->journal('agent.replay.rejected', $user, $replay, [
            'reason' => $reason !== null ? mb_substr(trim($reason), 0, 500) : null,
        ]);

        return $replay;
    }

    /**
     * One-click atomic rollback of a validated replay back to the previous published video.
     *
     * @return array<string,mixed>
     */
    public function rollback(TutorialReplayEntity $replay, UserEntity $user): array
    {
        if ($replay->getStatus() !== TutorialReplayEntity::STATUS_VALIDATED) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Seule une mise à jour déjà validée peut être annulée par retour arrière.',
            );
        }
        $base = $replay->getBaseAsset();
        $candidate = $replay->getCandidateAsset();
        if (!$candidate instanceof MediaAssetEntity || $base->getStatus() !== MediaAssetEntity::READY) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                "La version précédente n'est plus disponible pour un retour arrière.",
            );
        }

        /** @var array{swapped_lessons:int,courses:list<CourseEntity>} $result */
        $result = $this->em->wrapInTransaction(function () use ($replay, $base, $candidate, $user): array {
            $base->publishCandidate();
            $candidate->archiveVersion();

            $swapped = $this->swapLessonsVideo($candidate, $base);
            $replay->reject($user);
            $this->em->flush();

            return $swapped;
        });

        $this->markCoursesForReindex($result['courses']);
        $courseIds = array_values(array_map(static fn(CourseEntity $c): string => (string) $c->getId(), $result['courses']));

        $this->journal('agent.replay.rolled_back', $user, $replay, [
            'restored_asset_id' => (string) $base->getId(),
            'archived_asset_id' => (string) $candidate->getId(),
            'swapped_lessons' => $result['swapped_lessons'],
            'updated_courses' => $courseIds,
        ]);

        return [
            'replay' => $this->view($replay),
            'swapped_lessons' => $result['swapped_lessons'],
            'updated_courses' => $courseIds,
        ];
    }

    /**
     * @return array{swapped_lessons:int,courses:list<CourseEntity>}
     */
    private function swapLessonsVideo(MediaAssetEntity $from, MediaAssetEntity $to): array
    {
        /** @var list<LessonEntity> $lessons */
        $lessons = $this->em->getRepository(LessonEntity::class)->findBy([
            'workspace' => $from->getWorkspace(),
            'video' => $from,
        ]);
        $courses = [];
        $swapped = 0;
        foreach ($lessons as $lesson) {
            if ($lesson->getType() === LessonEntity::TUTORIAL) {
                $lesson->show($to);
            } elseif ($lesson->getType() === LessonEntity::SIMULATION) {
                $lesson->showSimulation($to, $lesson->getSimulationPassPercent());
            } else {
                continue;
            }
            $swapped++;
            $course = $lesson->getSection()->getCourse();
            $courses[(string) $course->getId()] = $course;
        }

        return [
            'swapped_lessons' => $swapped,
            'courses' => array_values($courses),
        ];
    }

    /** @param list<CourseEntity> $courses */
    private function markCoursesForReindex(array $courses): void
    {
        if ($courses === []) {
            return;
        }
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $conn = $this->em->getConnection();
        foreach ($courses as $course) {
            $bytes = $course->getId()->getValue()->getBytes();
            $conn->executeStatement(
                'UPDATE course SET updated_at = ? WHERE id = ?',
                [$now, $bytes],
                [ParameterType::STRING, ParameterType::BINARY],
            );
            $conn->executeStatement(
                "UPDATE knowledge_course SET indexed_at = '2000-01-01 00:00:00' WHERE course_id = ?",
                [$bytes],
                [ParameterType::BINARY],
            );
        }
    }

    /** @param list<CourseEntity> $courses */
    private function notifyEnrolledLearners(array $courses, TutorialReplayEntity $replay): int
    {
        $wsId = (string) $replay->getWorkspace()->getId();
        $version = $replay->getTargetVersion();
        $suffix = $version !== null ? " (version {$version})" : '';
        $notified = 0;

        foreach ($courses as $course) {
            if ($course->getStatus() !== CourseEntity::PUBLISHED) {
                continue;
            }
            /** @var list<EnrollmentEntity> $enrollments */
            $enrollments = $this->em->getRepository(EnrollmentEntity::class)->findBy([
                'workspace' => $replay->getWorkspace(),
                'course' => $course,
            ]);
            foreach ($enrollments as $enrollment) {
                $this->notifications->notify(
                    (string) $enrollment->getUser()->getId(),
                    $wsId,
                    'course_updated',
                    "Formation mise à jour : {$course->getTitle()}{$suffix}",
                    "/app/courses/{$course->getId()}",
                    'Des chapitres ont été mis à jour pour refléter la nouvelle version du logiciel.',
                );
                $notified++;
            }
        }

        return $notified;
    }

    /** @return list<array{id:string,title:string,status:string,lessons_count:int}> */
    private function impactedCourses(MediaAssetEntity $asset): array
    {
        /** @var list<LessonEntity> $lessons */
        $lessons = $this->em->getRepository(LessonEntity::class)->findBy([
            'workspace' => $asset->getWorkspace(),
            'video' => $asset,
        ]);
        $byCourse = [];
        foreach ($lessons as $lesson) {
            $course = $lesson->getSection()->getCourse();
            $cid = (string) $course->getId();
            if (!isset($byCourse[$cid])) {
                $byCourse[$cid] = [
                    'id' => $cid,
                    'title' => $course->getTitle(),
                    'status' => $course->getStatus(),
                    'lessons_count' => 0,
                ];
            }
            $byCourse[$cid]['lessons_count']++;
        }

        return array_values($byCourse);
    }

    /** @return array<int,array<string,mixed>> */
    private function chapterSnapshots(MediaAssetEntity $asset): array
    {
        $ready = $asset->getStatus() === MediaAssetEntity::READY;
        $output = $asset->getOutput();
        $image = fn(mixed $name): ?string => $ready && is_string($name)
            ? $this->store->getUrl($asset->prefix() . 'hls/' . $name, MediaPlayback::LINK_SECONDS)
            : null;
        $out = [];
        foreach ($this->playback->chapters($asset) as $c) {
            $step = (int) $c['step'];
            $out[$step] = [
                'step' => $step,
                'start_ms' => (int) $c['start_ms'],
                'end_ms' => (int) $c['end_ms'],
                'title' => (string) $c['title'],
                'thumbnail_url' => $image($output['thumbnails'][(string) $step] ?? null),
                'image_url' => $image($output['guide'][(string) $step] ?? null),
            ];
        }

        return $out;
    }

    /**
     * Payload delivered to the workstation when it starts a `replay_check` or `replay_chapters` run.
     *
     * @return array<string,mixed>|null
     */
    public function payloadForRun(TrainingRequestEntity $request, AgentRunKind $kind): ?array
    {
        if (!in_array($kind, [AgentRunKind::REPLAY_CHECK, AgentRunKind::REPLAY_CHAPTERS], true)) {
            return null;
        }
        $replay = $this->activeFor($request);
        if ($replay === null) {
            return null;
        }

        $base = $replay->getBaseAsset();
        $baselineChapters = $base->getNarration()['filmed'] ?? $base->getChapters();
        $totalSteps = $this->totalStepsOf($base);

        if ($kind === AgentRunKind::REPLAY_CHECK) {
            $replay->markChecking();
            $targetSteps = $totalSteps > 0 ? range(1, $totalSteps) : array_values(array_map(static fn(array $c): int => (int) $c['step'], $baselineChapters));
        } else {
            $replay->markRecording();
            $targetSteps = $replay->getChangedSteps();
        }

        return [
            'replay_id' => (string) $replay->getId(),
            'mode' => $kind === AgentRunKind::REPLAY_CHECK ? 'check' : 'chapters',
            'target_version' => $replay->getTargetVersion(),
            'target_steps' => $targetSteps,
            'baseline_steps' => $base->getSteps() ?? [],
            'baseline_chapters' => $baselineChapters,
        ];
    }

    /** Called by `RunRequestHandler` when a workstation finishes a replay run. */
    public function onRunEnded(AgentRunEntity $run, ?string $reason = null): void
    {
        $kind = $run->getKind();
        if (!in_array($kind, [AgentRunKind::REPLAY_CHECK, AgentRunKind::REPLAY_CHAPTERS], true)) {
            return;
        }
        $replay = $this->activeFor($run->getTrainingRequest());
        if ($replay === null) {
            return;
        }

        $status = $run->getStatus();
        if ($kind === AgentRunKind::REPLAY_CHECK) {
            if ($status === AgentRunStatus::POSTPONED) {
                $replay->markCheckQueued();
                return;
            }
            if ($status === AgentRunStatus::SUCCEEDED) {
                // Workstation succeeded without flagging any diff: mark up-to-date.
                if ($replay->getStatus() === TutorialReplayEntity::STATUS_CHECKING) {
                    $replay->recordDiff([], []);
                    if ($replay->getTargetVersion() !== null) {
                        $replay->getBaseAsset()->tagSoftwareVersion($replay->getTargetVersion());
                    }
                }
                return;
            }
            $replay->fail($reason ?? 'La vérification sur le poste a échoué.');
            return;
        }

        // REPLAY_CHAPTERS
        if ($status === AgentRunStatus::POSTPONED) {
            $replay->markRecordingQueued();
            return;
        }
        if ($status !== AgentRunStatus::SUCCEEDED && $replay->getCandidateAsset() === null) {
            $replay->fail($reason ?? 'Le ré-enregistrement des chapitres a échoué.');
        }
    }

    public function activeFor(TrainingRequestEntity $request): ?TutorialReplayEntity
    {
        $replay = $this->em->getRepository(TutorialReplayEntity::class)->findOneBy(
            ['trainingRequest' => $request, 'status' => TutorialReplayEntity::ACTIVE_STATUSES],
            ['createdAt' => 'DESC', 'id.value' => 'DESC'],
        );

        return $replay instanceof TutorialReplayEntity ? $replay : null;
    }

    public function find(string $id, WorkspaceEntity $workspace): ?TutorialReplayEntity
    {
        if (preg_match('/\A[0-9a-f-]{36}\z/i', $id) !== 1) {
            return null;
        }
        $replay = $this->em->find(TutorialReplayEntity::class, new Id($id));
        if (!$replay instanceof TutorialReplayEntity || !$replay->getWorkspace()->getId()->equals($workspace->getId())) {
            return null;
        }

        return $replay;
    }

    /**
     * List replays of the active workspace (under WorkspaceFilter).
     *
     * @return list<array<string,mixed>>
     */
    public function list(?string $requestId = null, ?string $softwareId = null, ?string $status = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('r')
            ->from(TutorialReplayEntity::class, 'r')
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id.value', 'DESC')
            ->setMaxResults(100);

        if ($requestId !== null && preg_match('/\A[0-9a-f-]{36}\z/i', $requestId) === 1) {
            $qb->andWhere('r.trainingRequest = :req')->setParameter('req', (new Id($requestId))->getValue()->getBytes());
        }
        if ($status !== null && trim($status) !== '') {
            $qb->andWhere('r.status = :st')->setParameter('st', trim($status));
        }

        /** @var list<TutorialReplayEntity> $replays */
        $replays = $qb->getQuery()->getResult();

        $tutorialsByReq = [];
        foreach ($this->em->getRepository(TutorialEntity::class)->findAll() as $tutorial) {
            $tutorialsByReq[(string) $tutorial->getTrainingRequest()->getId()] = $tutorial;
        }

        $out = [];
        foreach ($replays as $replay) {
            $tut = $tutorialsByReq[(string) $replay->getTrainingRequest()->getId()] ?? null;
            if ($softwareId !== null && $softwareId !== '') {
                if ($tut === null || $tut->getSoftware() === null || (string) $tut->getSoftware()->getId() !== $softwareId) {
                    continue;
                }
            }
            $out[] = $this->view($replay, $tut);
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public function view(TutorialReplayEntity $replay, ?TutorialEntity $tutorial = null): array
    {
        $request = $replay->getTrainingRequest();
        $base = $replay->getBaseAsset();
        $candidate = $replay->getCandidateAsset();
        if ($tutorial === null) {
            $tutorial = $this->em->getRepository(TutorialEntity::class)->findOneBy(['trainingRequest' => $request]);
        }
        $software = $tutorial?->getSoftware();

        return [
            'id' => (string) $replay->getId(),
            'request_id' => (string) $request->getId(),
            'title' => $tutorial?->getTitle() ?? $this->playback->tutorialTitle($base),
            'software' => $software === null ? null : [
                'id' => (string) $software->getId(),
                'name' => $software->getName(),
                'kind' => $software->getKind()->value,
                'version' => $software->getVersion(),
            ],
            'base_asset_id' => (string) $base->getId(),
            'base_version' => $base->getSoftwareVersion(),
            'candidate_asset_id' => $candidate === null ? null : (string) $candidate->getId(),
            'candidate_status' => $candidate?->getStatus(),
            'target_version' => $replay->getTargetVersion(),
            'status' => $replay->getStatus(),
            'changed_steps' => $replay->getChangedSteps(),
            'total_steps' => $this->totalStepsOf($base),
            'step_diffs' => $replay->getStepDiffs(),
            'failure_reason' => $replay->getFailureReason(),
            'created_at' => $replay->getCreatedAt()->getTimestamp(),
            'updated_at' => $replay->getUpdatedAt()->getTimestamp(),
            'validated_at' => $replay->getValidatedAt()?->getTimestamp(),
        ];
    }

    public static function freshnessOf(
        MediaAssetEntity $asset,
        ?SoftwareEntity $software,
        ?TutorialReplayEntity $activeReplay,
    ): string {
        return self::freshness($asset->getSoftwareVersion(), $software?->getVersion(), $activeReplay?->getStatus());
    }

    public static function freshness(?string $assetVersion, ?string $softwareVersion, ?string $replayStatus): string
    {
        if ($replayStatus !== null) {
            return match ($replayStatus) {
                TutorialReplayEntity::STATUS_READY_FOR_VALIDATION => 'pending_validation',
                TutorialReplayEntity::STATUS_DIFF_READY => 'diff_ready',
                default => 'updating',
            };
        }
        if ($softwareVersion !== null && $assetVersion !== $softwareVersion) {
            return 'outdated';
        }

        return 'up_to_date';
    }

    private function requireFilmedAsset(TrainingRequestEntity $request): MediaAssetEntity
    {
        $base = $this->media->latestReady($request);
        if ($base === null) {
            throw new InvalidArgumentException('Ce tutoriel ne possède pas encore de vidéo publiée.');
        }
        if ($base->is2d()) {
            throw new InvalidArgumentException('Le rejeu automatique par chapitre concerne uniquement les tutoriels filmés sur un logiciel.');
        }

        return $base;
    }

    private function assertNoActiveReplay(TrainingRequestEntity $request): void
    {
        if ($this->activeFor($request) !== null) {
            throw new TrainingRequestConflict(
                TrainingRequestConflict::BUSY,
                'Une mise à jour est déjà en cours ou en attente de validation pour ce tutoriel.',
            );
        }
    }

    private function resolveTargetVersion(TrainingRequestEntity $request, ?string $explicit): ?string
    {
        if ($explicit !== null && trim($explicit) !== '') {
            return mb_substr(trim($explicit), 0, 64);
        }
        $tutorial = $this->em->getRepository(TutorialEntity::class)->findOneBy(['trainingRequest' => $request]);

        return $tutorial?->getSoftware()?->getVersion();
    }

    private function totalStepsOf(MediaAssetEntity $asset): int
    {
        $etapes = $asset->getScenario()?->getScenario()['etapes'] ?? null;
        if (is_array($etapes) && $etapes !== []) {
            return count($etapes);
        }

        return count($asset->getNarration()['filmed'] ?? $asset->getChapters());
    }

    /**
     * @param array<mixed> $steps
     * @return list<int>
     */
    private function normalizeSteps(array $steps, int $totalSteps): array
    {
        $out = [];
        foreach ($steps as $s) {
            if (!is_int($s)) {
                throw new InvalidArgumentException('Les chapitres à refilmer doivent être des numéros entiers.');
            }
            if ($s < 1 || ($totalSteps > 0 && $s > $totalSteps)) {
                throw new InvalidArgumentException("Chapitre hors limites : {$s} (sur {$totalSteps}).");
            }
            $out[$s] = $s;
        }
        ksort($out, SORT_NUMERIC);

        return array_values($out);
    }

    /** @param array<string,mixed> $metadata */
    private function journal(string $event, UserEntity $user, TutorialReplayEntity $replay, array $metadata): void
    {
        $this->audit->recordBestEffort(
            $event,
            'success',
            'user',
            (string) $user->getId(),
            'tutorial_replay',
            (string) $replay->getId(),
            (string) $replay->getWorkspace()->getId(),
            $metadata + ['training_request_id' => (string) $replay->getTrainingRequest()->getId()],
        );
    }
}

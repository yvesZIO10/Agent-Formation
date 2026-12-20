<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Application\Services\Credits;
use Billing\Application\Services\LiveVoices;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Infrastructure\LiveSessions;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\RoleplayAttemptEntity;
use Learning\Domain\Entities\RoleplayScenarioEntity;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 17, PR 17.2: Learner runtime for AI Oral Roleplay (`LessonEntity::ROLEPLAY`).
 * - Enforces plan entitlement (`FEATURE_AI_ROLEPLAY`), attempt ceiling (<= 3), duration ceiling (<= 5 min),
 *   and Unified Credits (`Credits` + `LiveVoices` with per-session `max_minutes`).
 * - Supports both OpenAI WebRTC and Google Gemini Live (`googleLive.js`) via the 5th surface `'roleplay'`.
 * - Strictly neutral: never exposes provider names (`ProviderNames::hide()`) to learners.
 */
class RoleplayAttempts
{
    public const MAX_TRANSCRIPT_TURNS = 200;

    public function __construct(
        private EntityManagerInterface $em,
        private Roleplays $roleplays,
        private PlanEntitlements $entitlements,
        private Credits $credits,
        private LiveSessions $live,
        private LiveVoices $voices,
        private RoleplayEvaluator $evaluator,
        private XapiConnector $xapi,
        private SecurityAuditTrail $audit,
    ) {
    }

    /**
     * Returns the learner brief, limits, remaining attempts, neutral live transport, and attempt history.
     *
     * @return array<string,mixed>
     */
    public function viewForLearner(CourseEntity $course, LessonEntity $lesson, UserEntity $user): array
    {
        $workspace = $course->getWorkspace();
        $scenario = $this->roleplays->of($lesson);
        $entitled = $this->roleplays->canUseRoleplay($workspace);

        if ($scenario === null) {
            return [
                'configured' => false,
                'entitled_roleplay' => $entitled,
                'can_start' => false,
                'scenario' => null,
                'attempts' => [],
                'attempts_used' => 0,
                'attempts_remaining' => 0,
                'max_attempts' => RoleplayScenarioEntity::MAX_ATTEMPTS_CAP,
                'max_minutes' => RoleplayScenarioEntity::MAX_MINUTES_CAP,
                'live_transport' => $this->live->usesSocket('roleplay') ? 'socket' : 'webrtc',
            ];
        }

        $planQuota = $this->entitlements->quota($workspace, PlanEntitlements::QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER);
        $hardCap = $planQuota !== null ? min($planQuota, RoleplayScenarioEntity::MAX_ATTEMPTS_CAP) : RoleplayScenarioEntity::MAX_ATTEMPTS_CAP;
        $maxAttempts = min($scenario->getMaxAttempts(), $hardCap);
        $maxMinutes = min($scenario->getMaxMinutes(), RoleplayScenarioEntity::MAX_MINUTES_CAP);
        $attempts = $this->attemptsFor($scenario, $user);
        $used = count($attempts);
        $remaining = max(0, $maxAttempts - $used);

        return [
            'configured' => true,
            'entitled_roleplay' => $entitled,
            'can_start' => $entitled && $remaining > 0,
            'live_transport' => $this->live->usesSocket('roleplay') ? 'socket' : 'webrtc',
            'max_attempts' => $maxAttempts,
            'max_minutes' => $maxMinutes,
            'attempts_used' => $used,
            'attempts_remaining' => $remaining,
            'scenario' => [
                'id' => (string) $scenario->getId()->getValue(),
                'persona_name' => ProviderNames::hide($scenario->getPersonaName()),
                'persona_role' => ProviderNames::hide($scenario->getPersonaRole()),
                'persona_tone' => $scenario->getPersonaTone(),
                'scenario_context' => ProviderNames::hide($scenario->getScenarioContext()),
                'learner_objective' => ProviderNames::hide($scenario->getLearnerObjective()),
                'mode' => $scenario->getMode(),
                'pass_percent' => $scenario->getPassPercent(),
                'max_minutes' => $maxMinutes,
                'max_attempts' => $maxAttempts,
                'custom_compliance' => $scenario->isCustomCompliance(),
                'criteria_count' => count($scenario->getRubric()),
            ],
            'attempts' => array_map(fn(RoleplayAttemptEntity $a): array => $this->serializeAttempt($a), $attempts),
        ];
    }

    /**
     * Starts a new live oral roleplay attempt:
     * 1. Verifies `FEATURE_AI_ROLEPLAY` (403)
     * 2. Verifies scenario exists & attempts ceiling <= 3 (422)
     * 3. Verifies Unified Credits & member cap BEFORE opening any external live session (402)
     * 4. Opens live voice session (Google Gemini Live socket OR OpenAI WebRTC SDP)
     * 5. Opens `LiveVoices` metering with `max_minutes <= 5` and persists `RoleplayAttemptEntity`.
     *
     * @return array<string,mixed>
     */
    public function startAttempt(
        CourseEntity $course,
        LessonEntity $lesson,
        UserEntity $user,
        ?string $offerSdp,
    ): array {
        $workspace = $course->getWorkspace();
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_AI_ROLEPLAY);

        $scenario = $this->roleplays->of($lesson);
        if ($scenario === null) {
            throw new InvalidArgumentException('Aucun scénario n’est configuré pour cette mise en situation orale.');
        }

        $planQuota = $this->entitlements->quota($workspace, PlanEntitlements::QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER);
        if ($planQuota === 0) {
            throw new \Billing\Domain\Exceptions\FeatureNotIncludedException(
                PlanEntitlements::QUOTA_ROLEPLAY_ATTEMPTS_PER_LEARNER,
                PlanEntitlements::TIER_PRO,
                'Votre forfait actuel autorise 0 essai de mise en situation orale.',
            );
        }
        $hardCap = $planQuota !== null ? min($planQuota, RoleplayScenarioEntity::MAX_ATTEMPTS_CAP) : RoleplayScenarioEntity::MAX_ATTEMPTS_CAP;
        $maxAttempts = min($scenario->getMaxAttempts(), $hardCap);
        $maxMinutes = min($scenario->getMaxMinutes(), RoleplayScenarioEntity::MAX_MINUTES_CAP);

        $existing = $this->attemptsFor($scenario, $user);
        if (count($existing) >= $maxAttempts) {
            throw new InvalidArgumentException(sprintf(
                'Vous avez utilisé vos %d essais autorisés pour cette mise en situation orale.',
                $maxAttempts,
            ));
        }

        // Pre-flight credit check BEFORE touching any external live voice provider.
        $this->credits->assertCanConsume($workspace, null, $user->getId());

        $usesSocket = $this->live->usesSocket('roleplay');
        if (!$usesSocket) {
            $cleanSdp = trim((string) $offerSdp);
            if ($cleanSdp === '' || !str_starts_with($cleanSdp, 'v=0')) {
                throw new InvalidArgumentException('Offre audio WebRTC manquante ou invalide.');
            }
            $session = $this->live->openRoleplay($scenario, $cleanSdp);
            $connection = [
                'transport' => 'webrtc',
                'sdp' => $session['sdp'],
            ];
        } else {
            $session = $this->live->openRoleplayGoogle($scenario);
            $isConvAi = $session['provider'] === 'elevenlabs';
            $connection = [
                'transport' => 'socket',
                'socket' => $session['socket'],
                'token' => $session['token'],
                'handshake' => $isConvAi ? '' : base64_encode('models/' . $session['model']),
            ] + ($isConvAi ? [
                'protocol' => 'convai',
                'instructions' => $session['instructions'] ?? '',
                'voice_override' => $session['voice_override'] ?? '',
            ] : []);
        }

        // Open per-minute credit meter with strict roleplay duration ceiling (<= 5 min).
        $voiceId = $this->voices->open($workspace, $user, LiveSessions::meteredModel($session), $maxMinutes, $session['call'] ?? null);

        // Mark any previously unfinished attempt as cancelled cleanly before recording the new one.
        foreach ($existing as $prev) {
            if ($prev->getStatus() === RoleplayAttemptEntity::STATUS_IN_PROGRESS) {
                $prev->cancel($prev->getDurationSeconds());
            }
        }

        $attempt = new RoleplayAttemptEntity($scenario, $user);
        $this->em->persist($attempt);
        $this->em->flush();

        $usedNow = count($existing) + 1;

        return [
            'attempt_id' => (string) $attempt->getId()->getValue(),
            'attempt_number' => $usedNow,
            'max_attempts' => $maxAttempts,
            'attempts_remaining' => max(0, $maxAttempts - $usedNow),
            'max_minutes' => $maxMinutes,
            'voice_id' => $voiceId,
            'connection' => $connection,
        ];
    }

    /**
     * Closes an active learner attempt, settles `LiveVoices`, and persists the sanitized timestamped transcript.
     * Strictly scoped by `(workspace_id, scenario_id, user_id)`.
     *
     * @param list<mixed> $rawTranscript
     * @return array<string,mixed>
     */
    public function finishAttempt(
        CourseEntity $course,
        LessonEntity $lesson,
        UserEntity $user,
        string $attemptId,
        array $rawTranscript,
        int $durationSeconds,
        ?string $voiceId,
        bool $cancelled = false,
    ): array {
        $scenario = $this->roleplays->of($lesson);
        if ($scenario === null) {
            throw new InvalidArgumentException('Scénario introuvable.');
        }

        $attempt = $this->em->getRepository(RoleplayAttemptEntity::class)->findOneBy([
            'id.value' => (new Id($attemptId))->getValue(),
            'workspace' => $course->getWorkspace(),
            'scenario' => $scenario,
            'user' => $user,
        ]);
        if (!$attempt instanceof RoleplayAttemptEntity) {
            throw new InvalidArgumentException('Tentative introuvable pour cet apprenant.');
        }

        if ($voiceId !== null && trim($voiceId) !== '') {
            try {
                $this->voices->signalForOwner(trim($voiceId), $course->getWorkspace(), $user, true);
            } catch (\Throwable) {
                // Best-effort settlement: never lose the learner's recorded transcript.
            }
        }

        $maxSeconds = min($scenario->getMaxMinutes(), RoleplayScenarioEntity::MAX_MINUTES_CAP) * 60;
        $clampedDuration = max(0, min($maxSeconds, $durationSeconds));
        $transcript = self::normalizeTranscript($rawTranscript, $maxSeconds);

        if ($attempt->getStatus() === RoleplayAttemptEntity::STATUS_IN_PROGRESS) {
            if ($cancelled) {
                $attempt->cancel($clampedDuration, $transcript);
                $this->em->flush();
            } else {
                $attempt->complete($clampedDuration, $transcript);
                $evaluation = $this->evaluator->evaluate($scenario, $transcript, $clampedDuration);
                $attempt->recordEvaluation(
                    $evaluation['score_percent'],
                    $evaluation['passed'],
                    $evaluation,
                );
                $this->em->flush();
                $this->xapi->recordRoleplayCompleted(
                    $course,
                    $lesson,
                    $user,
                    $evaluation['score_percent'],
                    $evaluation['passed'],
                    false,
                );
            }
        }

        $maxAttempts = min($scenario->getMaxAttempts(), RoleplayScenarioEntity::MAX_ATTEMPTS_CAP);
        $attempts = $this->attemptsFor($scenario, $user);

        return [
            'attempt' => $this->serializeAttempt($attempt),
            'attempts_used' => count($attempts),
            'attempts_remaining' => max(0, $maxAttempts - count($attempts)),
            'lesson_passed' => $this->passed($lesson, $user),
        ];
    }

    /**
     * Lot 17, PR 17.3: Server-side completion predicate used by `Catalogue::record()`.
     * For Enterprise certifying custom compliance scenarios, explicit trainer sign-off (`STATUS_REVIEWED`) is required.
     */
    public function passed(LessonEntity $lesson, UserEntity $user): bool
    {
        $scenario = $this->roleplays->of($lesson);
        if ($scenario === null) {
            return false;
        }
        $requiresSignoff = $scenario->isCustomCompliance()
            && $scenario->getMode() === RoleplayScenarioEntity::MODE_CERTIFYING;

        foreach ($this->attemptsFor($scenario, $user) as $attempt) {
            if ($attempt->isPassed() !== true) {
                continue;
            }
            if ($requiresSignoff && $attempt->getStatus() !== RoleplayAttemptEntity::STATUS_REVIEWED) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Lot 17, PR 17.3: Trainer review queue — lists workspace-scoped roleplay attempts with full context.
     *
     * @return list<array<string,mixed>>
     */
    public function listWorkspaceAttempts(WorkspaceEntity $workspace, ?string $statusFilter = null): array
    {
        $allowedStatuses = [
            RoleplayAttemptEntity::STATUS_EVALUATED,
            RoleplayAttemptEntity::STATUS_REVIEWED,
            RoleplayAttemptEntity::STATUS_COMPLETED,
        ];
        $criteria = [
            'workspace' => $workspace,
            'status' => in_array($statusFilter, $allowedStatuses, true) ? $statusFilter : $allowedStatuses,
        ];

        /** @var list<RoleplayAttemptEntity> $attempts */
        $attempts = $this->em->getRepository(RoleplayAttemptEntity::class)->findBy(
            $criteria,
            ['startedAt' => 'DESC'],
            100,
        );

        $rows = [];
        foreach ($attempts as $attempt) {
            $scenario = $attempt->getScenario();
            $lesson = $scenario->getLesson();
            $course = $lesson->getSection()->getCourse();
            $learner = $attempt->getUser();
            $learnerName = trim($learner->getFirstName()->value . ' ' . $learner->getLastName()->value);
            if ($learnerName === '') {
                $learnerName = $learner->getEmail()->value;
            }

            $rows[] = $this->serializeAttempt($attempt) + [
                'course_id' => (string) $course->getId()->getValue(),
                'course_title' => ProviderNames::hide($course->getTitle()),
                'lesson_id' => (string) $lesson->getId()->getValue(),
                'lesson_title' => ProviderNames::hide($lesson->getTitle()),
                'persona_name' => ProviderNames::hide($scenario->getPersonaName()),
                'mode' => $scenario->getMode(),
                'pass_percent' => $scenario->getPassPercent(),
                'custom_compliance' => $scenario->isCustomCompliance(),
                'learner_id' => (string) $learner->getId()->getValue(),
                'learner_name' => $learnerName,
                'learner_email' => $learner->getEmail()->value,
            ];
        }

        return $rows;
    }

    /**
     * Lot 17, PR 17.3: Trainer manual review override — updates score/passed/note, records HMAC audit
     * (`roleplay.attempt.reviewed`) and emits xAPI statement. Returns attempt + course/lesson/learner entities
     * so the caller can trigger `Catalogue::record()` (Tracking + Certificates).
     *
     * @return array{attempt:array<string,mixed>,course:CourseEntity,lesson:LessonEntity,learner:UserEntity}
     */
    public function reviewAttempt(
        WorkspaceEntity $workspace,
        string $attemptId,
        UserEntity $reviewer,
        int $scorePercent,
        bool $passed,
        ?string $note,
    ): array {
        $attempt = $this->em->getRepository(RoleplayAttemptEntity::class)->findOneBy([
            'id.value' => (new Id($attemptId))->getValue(),
            'workspace' => $workspace,
        ]);
        if (!$attempt instanceof RoleplayAttemptEntity) {
            throw new InvalidArgumentException('Tentative introuvable dans cette entreprise.');
        }

        $reviewableStatuses = [
            RoleplayAttemptEntity::STATUS_COMPLETED,
            RoleplayAttemptEntity::STATUS_EVALUATED,
            RoleplayAttemptEntity::STATUS_REVIEWED,
        ];
        if (!in_array($attempt->getStatus(), $reviewableStatuses, true)) {
            throw new InvalidArgumentException('Seule une tentative terminée peut être révisée.');
        }

        $cleanScore = max(0, min(100, $scorePercent));
        $cleanNote = $note !== null ? ProviderNames::hide(trim($note)) : null;
        $attempt->review($reviewer, $cleanScore, $passed, $cleanNote);
        $this->em->flush();

        $scenario = $attempt->getScenario();
        $lesson = $scenario->getLesson();
        $course = $lesson->getSection()->getCourse();
        $learner = $attempt->getUser();

        $this->audit->recordBestEffort(
            'roleplay.attempt.reviewed',
            'success',
            'user',
            (string) $reviewer->getId()->getValue(),
            'roleplay_attempt',
            (string) $attempt->getId()->getValue(),
            (string) $workspace->getId()->getValue(),
            [
                'score_percent' => $cleanScore,
                'validated' => $passed,
                'custom_compliance' => $scenario->isCustomCompliance(),
            ],
        );

        $this->xapi->recordRoleplayCompleted(
            $course,
            $lesson,
            $learner,
            $cleanScore,
            $passed,
            true,
        );

        return [
            'attempt' => $this->serializeAttempt($attempt),
            'course' => $course,
            'lesson' => $lesson,
            'learner' => $learner,
        ];
    }

    /**
     * Normalizes & sanitizes a timestamped roleplay transcript (learner + persona turns).
     *
     * @param list<mixed> $raw
     * @return list<array{role:string,text:string,t_sec:int}>
     */
    public static function normalizeTranscript(array $raw, int $maxSeconds): array
    {
        $out = [];
        foreach (array_slice($raw, 0, self::MAX_TRANSCRIPT_TURNS) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $text = ProviderNames::hide(trim((string) ($entry['text'] ?? '')));
            if ($text === '') {
                continue;
            }
            $role = ($entry['role'] ?? '') === 'persona' ? 'persona' : 'learner';
            $tSec = isset($entry['t_sec']) && is_numeric($entry['t_sec'])
                ? max(0, min($maxSeconds, (int) $entry['t_sec']))
                : 0;

            $out[] = [
                'role' => $role,
                'text' => mb_substr($text, 0, 2000),
                't_sec' => $tSec,
            ];
        }

        return $out;
    }

    /**
     * @return list<RoleplayAttemptEntity>
     */
    private function attemptsFor(RoleplayScenarioEntity $scenario, UserEntity $user): array
    {
        return $this->em->getRepository(RoleplayAttemptEntity::class)->findBy(
            [
                'workspace' => $scenario->getWorkspace(),
                'scenario' => $scenario,
                'user' => $user,
            ],
            ['startedAt' => 'DESC'],
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function serializeAttempt(RoleplayAttemptEntity $attempt): array
    {
        $scenario = $attempt->getScenario();
        $requiresSignoff = $scenario->isCustomCompliance()
            && $scenario->getMode() === RoleplayScenarioEntity::MODE_CERTIFYING;
        $reviewer = $attempt->getReviewer();
        $reviewerName = $reviewer !== null
            ? trim($reviewer->getFirstName()->value . ' ' . $reviewer->getLastName()->value)
            : null;
        if ($reviewerName === '') {
            $reviewerName = $reviewer?->getEmail()->value;
        }

        return [
            'id' => (string) $attempt->getId()->getValue(),
            'status' => $attempt->getStatus(),
            'duration_seconds' => $attempt->getDurationSeconds(),
            'score_percent' => $attempt->getScorePercent(),
            'passed' => $attempt->isPassed(),
            'awaiting_signoff' => $requiresSignoff
                && $attempt->getStatus() === RoleplayAttemptEntity::STATUS_EVALUATED
                && $attempt->isPassed() === true,
            'transcript' => $attempt->getTranscript() ?? [],
            'evaluation' => $attempt->getEvaluation(),
            'reviewer_name' => $reviewerName,
            'reviewer_note' => $attempt->getReviewerNote() !== null ? ProviderNames::hide($attempt->getReviewerNote()) : null,
            'reviewed_at' => $attempt->getReviewedAt()?->getTimestamp(),
            'started_at' => $attempt->getStartedAt()->getTimestamp(),
            'completed_at' => $attempt->getCompletedAt()?->getTimestamp(),
        ];
    }
}

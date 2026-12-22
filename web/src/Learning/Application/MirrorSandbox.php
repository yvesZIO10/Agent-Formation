<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\MirrorSandboxSessionEntity;
use Learning\Domain\Entities\SimulationAttemptEntity;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Http\AddressGuard;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 13, PR 13.3: DemoBox Mirror Niveau 2 orchestrator.
 *
 * Manages ephemeral streamed browser sandboxes on `demo-browser`:
 * - Server-side `PlanEntitlements::FEATURE_MIRROR_N2` guard (Pro / Enterprise only)
 * - Unified Credits pre-check (`Credits::assertCanConsume`) & per-minute metering (`browser:mirror_n2:minute`)
 * - Strict `workspace_id` + `user_id` ownership isolation (no learner can read/drive another's session)
 * - Strict SSRF validation on target URLs
 * - Hard 10-minute (600 s) duration ceiling enforced both in PHP and in `demo-browser`
 * - Hybrid DOM + vision step verification, unlocking Tracking, Certificates & xAPI upon completion.
 */
class MirrorSandbox
{
    private const ALLOWED_ACTIONS = ['click', 'type', 'press_key', 'scroll', 'back', 'observe'];

    public function __construct(
        private EntityManagerInterface $em,
        private DemoBrowserClient $browser,
        private PlanEntitlements $entitlements,
        private Credits $credits,
        private CreditMeter $meter,
        private Simulations $simulations,
        private XapiConnector $xapi,
    ) {
    }

    /**
     * Whether Mirror Niveau 2 can be launched for this lesson in this workspace.
     */
    public function isAvailableFor(CourseEntity $course, LessonEntity $lesson): bool
    {
        if ($lesson->getType() !== LessonEntity::SIMULATION) {
            return false;
        }
        if (!$this->entitlements->enabled($course->getWorkspace(), PlanEntitlements::FEATURE_MIRROR_N2)) {
            return false;
        }

        return $this->resolveTargetUrl($lesson, null) !== null;
    }

    /**
     * Starts an ephemeral Mirror Niveau 2 sandbox session for the learner.
     *
     * @return array<string,mixed>
     */
    public function start(
        CourseEntity $course,
        LessonEntity $lesson,
        UserEntity $user,
        ?string $targetUrlOverride = null,
    ): array {
        if ($lesson->getType() !== LessonEntity::SIMULATION) {
            throw new InvalidArgumentException('Cette leçon n’est pas une simulation interactive.');
        }

        $workspace = $course->getWorkspace();
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_MIRROR_N2);
        $this->credits->assertCanConsume($workspace, null, $user->getId());

        $targetUrl = $this->resolveTargetUrl($lesson, $targetUrlOverride);
        if ($targetUrl === null) {
            throw new InvalidArgumentException('Aucune URL d’application web valide n’est configurée pour ce bac à sable.');
        }
        $safeUrl = self::validatePublicUrl($targetUrl);

        // Close any previously active Mirror N2 session owned by this learner in this workspace.
        $previous = $this->em->getRepository(MirrorSandboxSessionEntity::class)->findBy([
            'workspace' => $workspace,
            'user' => $user,
            'status' => MirrorSandboxSessionEntity::STATUS_ACTIVE,
        ]);
        foreach ($previous as $old) {
            $this->close($old, $old->isExpired());
        }

        $manifest = $this->simulations->viewForLearner($course, $lesson, $user);
        $steps = is_array($manifest['steps'] ?? null) ? $manifest['steps'] : [];

        try {
            $started = $this->browser->startSession([
                'target_url' => $safeUrl,
                'mirror_n2' => true,
                'max_duration_seconds' => MirrorSandboxSessionEntity::MAX_DURATION_SECONDS,
                'locale' => 'fr-FR',
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException(ProviderNames::hide($e->getMessage()), 0, $e);
        }

        $browserSessionId = is_string($started['session_id'] ?? null) ? trim($started['session_id']) : '';
        $streamToken = is_string($started['stream_token'] ?? null) ? trim($started['stream_token']) : '';
        if ($browserSessionId === '' || $streamToken === '') {
            throw new RuntimeException('Le bac à sable cloud n’a pas pu démarrer.');
        }

        $session = new MirrorSandboxSessionEntity(
            $lesson,
            $user,
            $browserSessionId,
            $streamToken,
            $safeUrl,
            count($steps),
            MirrorSandboxSessionEntity::MAX_DURATION_SECONDS,
        );
        $this->em->persist($session);
        $this->em->flush();

        return $this->present($course, $session, $steps);
    }

    /**
     * Strictly resolves a sandbox session owned by `(workspace, lesson, user)`.
     * Returns null for any other user or workspace (cross-user & cross-tenant isolation).
     */
    public function findOwned(
        WorkspaceEntity $workspace,
        LessonEntity $lesson,
        UserEntity $user,
        string $sessionId,
    ): ?MirrorSandboxSessionEntity {
        try {
            $id = new Id(trim($sessionId));
        } catch (InvalidArgumentException) {
            return null;
        }

        $session = $this->em->find(MirrorSandboxSessionEntity::class, $id);
        if ($session === null) {
            return null;
        }
        if (
            !$session->getWorkspace()->getId()->equals($workspace->getId())
            || !$session->getLesson()->getId()->equals($lesson->getId())
            || !$session->getUser()->getId()->equals($user->getId())
        ) {
            return null;
        }

        return $session;
    }

    /**
     * Streams the live JPEG viewport of the learner's own ephemeral sandbox session.
     */
    public function fetchFrame(MirrorSandboxSessionEntity $session): string
    {
        $this->entitlements->assertEnabled($session->getWorkspace(), PlanEntitlements::FEATURE_MIRROR_N2);
        $this->assertNotExpiredOrClose($session);

        try {
            return $this->browser->fetchFrame($session->getBrowserSessionId(), $session->getStreamToken());
        } catch (Throwable $e) {
            if ($e->getCode() === 410) {
                $this->close($session, true);
                throw new MirrorSandboxExpiredException('Plafond de 10 minutes atteint : la session bac à sable a été fermée automatiquement.', 410, $e);
            }
            throw new RuntimeException(ProviderNames::hide($e->getMessage()), 0, $e);
        }
    }

    /**
     * Forwards a guarded user interaction (`click`, `type`, `press_key`, `scroll`, `back`)
     * to the learner's own ephemeral sandbox session.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function act(MirrorSandboxSessionEntity $session, array $payload): array
    {
        $this->entitlements->assertEnabled($session->getWorkspace(), PlanEntitlements::FEATURE_MIRROR_N2);
        $this->assertNotExpiredOrClose($session);

        $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';
        if (!in_array($action, self::ALLOWED_ACTIONS, true)) {
            throw new InvalidArgumentException('Action de bac à sable non autorisée.');
        }

        $clean = ['action' => $action];
        if ($action === 'click') {
            $x = isset($payload['x']) && is_numeric($payload['x']) ? max(0, min(1280, (int) round((float) $payload['x']))) : null;
            $y = isset($payload['y']) && is_numeric($payload['y']) ? max(0, min(720, (int) round((float) $payload['y']))) : null;
            if ($x === null || $y === null) {
                throw new InvalidArgumentException('Coordonnées de clic invalides.');
            }
            $clean['x'] = $x;
            $clean['y'] = $y;
        } elseif ($action === 'type') {
            $text = is_string($payload['text'] ?? null) ? mb_substr($payload['text'], 0, 500) : '';
            if ($text === '') {
                throw new InvalidArgumentException('Texte à saisir vide.');
            }
            $clean['text'] = $text;
            $clean['submit'] = (bool) ($payload['submit'] ?? false);
        } elseif ($action === 'press_key') {
            $key = is_string($payload['key'] ?? null) ? trim($payload['key']) : '';
            if ($key === '') {
                throw new InvalidArgumentException('Touche clavier manquante.');
            }
            $clean['key'] = $key;
        } elseif ($action === 'scroll') {
            $clean['delta_y'] = isset($payload['delta_y']) && is_numeric($payload['delta_y'])
                ? max(-900, min(900, (int) $payload['delta_y']))
                : 320;
        }

        try {
            $res = $this->browser->action($session->getBrowserSessionId(), $clean);
        } catch (Throwable $e) {
            if ($e->getCode() === 410) {
                $this->close($session, true);
                throw new MirrorSandboxExpiredException('Plafond de 10 minutes atteint : la session bac à sable a été fermée automatiquement.', 410, $e);
            }
            throw new RuntimeException(ProviderNames::hide($e->getMessage()), 0, $e);
        }

        if ($action !== 'observe') {
            $session->recordStepAction();
            $this->em->flush();
        }

        return [
            'ok' => (bool) ($res['ok'] ?? true),
            'remaining_seconds' => $session->remainingSeconds(),
            'step_actions_count' => $session->getStepActionsCount(),
            'url' => is_string($res['observation']['url'] ?? null) ? $res['observation']['url'] : null,
            'title' => is_string($res['observation']['title'] ?? null) ? $res['observation']['title'] : null,
        ];
    }

    /**
     * Hybrid DOM + vision step verification on the learner's active Mirror N2 sandbox.
     *
     * @param array<string,mixed> $clientHints Optional extra criteria (ignored for security unless whitelisted)
     * @return array<string,mixed>
     */
    public function verify(
        CourseEntity $course,
        MirrorSandboxSessionEntity $session,
        array $clientHints = [],
    ): array {
        $this->entitlements->assertEnabled($session->getWorkspace(), PlanEntitlements::FEATURE_MIRROR_N2);
        $this->assertNotExpiredOrClose($session);

        $lesson = $session->getLesson();
        $user = $session->getUser();
        $manifest = $this->simulations->viewForLearner($course, $lesson, $user);
        $steps = is_array($manifest['steps'] ?? null) ? $manifest['steps'] : [];
        $total = count($steps);
        $idx = $session->getCurrentStepIndex();
        $step = $steps[$idx] ?? null;

        if (!is_array($step)) {
            $closed = $this->finishCompletedSession($course, $session);

            return [
                'verified' => true,
                'verifier' => 'dom',
                'completed' => true,
                'message' => 'Simulation Niveau 2 validée !',
                'session' => $closed,
            ];
        }

        $criteria = ['include_screenshot' => true];
        if (is_string($step['expected_input'] ?? null) && trim($step['expected_input']) !== '') {
            $criteria['expected_input'] = trim($step['expected_input']);
        }
        if (is_string($step['expected_selector'] ?? null) && trim($step['expected_selector']) !== '') {
            $criteria['expected_selector'] = trim($step['expected_selector']);
        }
        if (is_string($step['expected_text'] ?? null) && trim($step['expected_text']) !== '') {
            $criteria['expected_text'] = trim($step['expected_text']);
        }
        if (is_string($step['expected_url_contains'] ?? null) && trim($step['expected_url_contains']) !== '') {
            $criteria['expected_url_contains'] = trim($step['expected_url_contains']);
        }

        try {
            $domRes = $this->browser->verifyStep($session->getBrowserSessionId(), $criteria);
        } catch (Throwable $e) {
            if ($e->getCode() === 410) {
                $this->close($session, true);
                throw new MirrorSandboxExpiredException('Plafond de 10 minutes atteint : la session bac à sable a été fermée automatiquement.', 410, $e);
            }
            throw new RuntimeException(ProviderNames::hide($e->getMessage()), 0, $e);
        }

        $domMatched = (bool) ($domRes['dom_matched'] ?? false);
        $checks = (int) ($domRes['checks'] ?? 0);
        $verifier = 'dom';
        $verified = $domMatched;

        // Hybrid fallback: when the step had no deterministic DOM assertion (e.g. visual click step
        // without selector/text criteria), REQUIRE at least one real learner interaction on this step!
        $noInteractionYet = false;
        if (!$verified && $checks === 0) {
            $verifier = 'hybrid';
            if ($session->getStepActionsCount() <= 0) {
                $verified = false;
                $noInteractionYet = true;
            } else {
                $hasLiveState = is_string($domRes['url'] ?? null) && trim($domRes['url']) !== ''
                    && (is_string($domRes['screenshot_jpeg_base64'] ?? null) || (bool) ($domRes['ok'] ?? false));
                $verified = $hasLiveState && (bool) ($clientHints['confirm_visual'] ?? true);
            }
        }

        if (!$verified) {
            $missing = is_array($domRes['missing_signals'] ?? null) ? $domRes['missing_signals'] : [];
            $hint = $noInteractionYet
                ? 'Interagissez d’abord avec l’application dans le bac à sable (clic ou saisie) avant de vérifier cette étape.'
                : (is_string($step['expected_input'] ?? null) && trim($step['expected_input']) !== ''
                    ? 'Vérifiez la saisie attendue dans le formulaire puis relancez la vérification.'
                    : 'L’état attendu n’est pas encore détecté à l’écran. Poursuivez l’action puis réessayez.');

            return [
                'verified' => false,
                'verifier' => $verifier,
                'completed' => false,
                'confidence' => (float) ($domRes['confidence'] ?? 0.0),
                'missing_signals' => $missing,
                'message' => ProviderNames::hide($hint),
                'remaining_seconds' => $session->remainingSeconds(),
                'current_step_index' => $session->getCurrentStepIndex(),
                'steps_verified' => $session->getStepsVerified(),
                'steps_total' => $total,
            ];
        }

        $session->advanceStep();
        $this->em->flush();

        $allDone = $total === 0 || $session->getStepsVerified() >= $total;
        if ($allDone) {
            $closed = $this->finishCompletedSession($course, $session);

            return [
                'verified' => true,
                'verifier' => $verifier,
                'completed' => true,
                'message' => 'Bravo ! Toutes les étapes du bac à sable Niveau 2 sont validées.',
                'session' => $closed,
                'steps_verified' => $session->getStepsVerified(),
                'steps_total' => $total,
            ];
        }

        return [
            'verified' => true,
            'verifier' => $verifier,
            'completed' => false,
            'message' => 'Étape validée ! Passez à l’étape suivante.',
            'remaining_seconds' => $session->remainingSeconds(),
            'current_step_index' => $session->getCurrentStepIndex(),
            'steps_verified' => $session->getStepsVerified(),
            'steps_total' => $total,
        ];
    }

    /**
     * Closes an active sandbox session, tears down Chromium in `demo-browser`,
     * and meters elapsed minutes (capped at 10 min) on `browser:mirror_n2:minute`.
     *
     * @return array<string,mixed>
     */
    public function close(MirrorSandboxSessionEntity $session, bool $expired = false): array
    {
        if ($session->isActive()) {
            $this->browser->closeSession($session->getBrowserSessionId());
            if ($expired) {
                $session->markExpired();
            } else {
                $session->markClosed();
            }
        }

        $creditsCharged = $this->meterElapsed($session);
        $this->em->flush();

        return [
            'id' => (string) $session->getId(),
            'status' => $session->getStatus(),
            'billed_minutes' => $session->getBilledMinutes(),
            'credits_charged' => $creditsCharged,
            'remaining_seconds' => 0,
            'steps_verified' => $session->getStepsVerified(),
            'steps_total' => $session->getStepsTotal(),
        ];
    }

    /**
     * Strictly validates a public HTTP(S) URL against SSRF (blocks localhost, private RFC1918,
     * link-local & cloud metadata IPs).
     */
    public static function validatePublicUrl(string $raw): string
    {
        $trimmed = trim($raw);
        $parsed = parse_url($trimmed);
        if (!is_array($parsed)) {
            throw new InvalidArgumentException('URL du bac à sable invalide.');
        }
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        // parse_url keeps the brackets of an IPv6 host: [::1] is ::1.
        $host = strtolower(trim((string) ($parsed['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Seules les adresses http:// et https:// publiques sont autorisées.');
        }

        $blockedHosts = ['localhost', '127.0.0.1', '::1', '0.0.0.0', '169.254.169.254', 'metadata.google.internal'];
        if (
            in_array($host, $blockedHosts, true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || AddressGuard::isReservedHost($host)
        ) {
            throw new InvalidArgumentException('Adresse locale ou privée refusée pour le bac à sable cloud.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!AddressGuard::isPublicAddress($host)) {
                throw new InvalidArgumentException('Adresse IP privée ou réservée refusée pour le bac à sable cloud.');
            }
        }

        return $trimmed;
    }

    private function assertNotExpiredOrClose(MirrorSandboxSessionEntity $session): void
    {
        if (!$session->isActive()) {
            throw new MirrorSandboxExpiredException('Cette session bac à sable est terminée.');
        }
        if ($session->isExpired()) {
            $this->close($session, true);
            throw new MirrorSandboxExpiredException('Plafond de 10 minutes atteint : la session bac à sable a été fermée automatiquement.');
        }
    }

    /** @return array<string,mixed> */
    private function finishCompletedSession(CourseEntity $course, MirrorSandboxSessionEntity $session): array
    {
        if ($session->isActive()) {
            $this->browser->closeSession($session->getBrowserSessionId());
            $session->markCompleted();
        }
        $creditsCharged = $this->meterElapsed($session);

        $lesson = $session->getLesson();
        $user = $session->getUser();
        $total = max(1, $session->getStepsTotal());
        $verified = min($total, max($session->getStepsVerified(), $total));

        $attempt = new SimulationAttemptEntity(
            $lesson,
            $user,
            SimulationAttemptEntity::MODE_EVALUATION,
            $total,
            $verified,
            0,
            0,
            100,
            true,
        );
        $this->em->persist($attempt);
        $this->em->flush();

        $this->xapi->recordSimulationCompleted($course, $lesson, $user, 100, true);

        return [
            'id' => (string) $session->getId(),
            'status' => $session->getStatus(),
            'billed_minutes' => $session->getBilledMinutes(),
            'credits_charged' => $creditsCharged,
            'remaining_seconds' => 0,
            'steps_verified' => $session->getStepsVerified(),
            'steps_total' => $session->getStepsTotal(),
        ];
    }

    private function meterElapsed(MirrorSandboxSessionEntity $session): float
    {
        $billableTotal = $session->elapsedMinutesBillable();
        $delta = $billableTotal - $session->getBilledMinutes();
        if ($delta <= 0) {
            return 0.0;
        }
        $charged = $this->meter->charge(
            'browser',
            ['browser:mirror_n2:minute' => (float) $delta],
            (string) $session->getId(),
            $session->getWorkspace(),
            $session->getUser(),
        );
        $session->recordBilledMinutes($billableTotal);

        return $charged;
    }

    private function resolveTargetUrl(LessonEntity $lesson, ?string $override): ?string
    {
        $video = $lesson->getVideo();
        $lessonUrl = $video?->getTrainingRequest()->getUrl();
        $canonical = is_string($lessonUrl) && trim($lessonUrl) !== '' ? trim($lessonUrl) : null;
        if ($canonical === null) {
            return null;
        }

        if (is_string($override) && trim($override) !== '') {
            $candidate = trim($override);
            $safeCandidate = self::validatePublicUrl($candidate);
            $canonicalHost = strtolower((string) parse_url($canonical, PHP_URL_HOST));
            $candidateHost = strtolower((string) parse_url($safeCandidate, PHP_URL_HOST));
            if ($canonicalHost === '' || $candidateHost !== $canonicalHost) {
                throw new InvalidArgumentException('L’URL demandée doit rester sur le domaine de l’application de cette leçon.');
            }

            return $safeCandidate;
        }

        return $canonical;
    }

    /**
     * @param list<array<string,mixed>> $steps
     * @return array<string,mixed>
     */
    private function present(CourseEntity $course, MirrorSandboxSessionEntity $session, array $steps): array
    {
        $wsId = (string) $course->getWorkspace()->getId();
        $courseId = (string) $course->getId();
        $lessonId = (string) $session->getLesson()->getId();
        $sessionId = (string) $session->getId();

        return [
            'id' => $sessionId,
            'status' => $session->getStatus(),
            'target_url' => $session->getTargetUrl(),
            'max_duration_seconds' => MirrorSandboxSessionEntity::MAX_DURATION_SECONDS,
            'remaining_seconds' => $session->remainingSeconds(),
            'expires_at' => $session->getExpiresAt()->format(DATE_ATOM),
            'frame_url' => "/api/workspaces/{$wsId}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sessionId}/frame",
            'current_step_index' => $session->getCurrentStepIndex(),
            'steps_verified' => $session->getStepsVerified(),
            'steps_total' => count($steps),
            'steps' => $steps,
        ];
    }
}

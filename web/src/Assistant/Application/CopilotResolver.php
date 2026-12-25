<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Application\TrainingRequests;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Assistant\Domain\Entities\CopilotStepSignatureEntity;
use Assistant\Domain\Entities\CopilotUnansweredGapEntity;
use Assistant\Domain\Exceptions\VisualCaptureNotEnabledException;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Shared\Domain\PiiRedactor;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.1: In-The-Flow Copilot Resolver (`POST /api/copilot/resolve`).
 * Resolves live user context (normalized URL / DOM hint or desktop process / window title)
 * against workspace-scoped `copilot_step_signature` entries and verified `WorkspaceKnowledge`
 * WITHOUT requiring screenshots, tracks C6 per-step friction metrics, and captures unanswered gaps.
 */
final class CopilotResolver
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private WorkspaceKnowledge $knowledge,
        private TrainingRequests $trainingRequests,
    ) {
    }

    /**
     * Strips query strings and masks UUIDs / numeric entity IDs from a URL so step matching
     * never stores tokens or PII while generalizing across records (`/orders/98421/edit` -> `/orders/:id/edit`).
     *
     * @return array{host:?string,path:?string}
     */
    public static function normalizeUrl(?string $rawUrl): array
    {
        $clean = trim((string) $rawUrl);
        if ($clean === '') {
            return ['host' => null, 'path' => null];
        }
        $parts = parse_url($clean);
        if (!is_array($parts) || empty($parts['host'])) {
            return ['host' => null, 'path' => null];
        }
        $host = strtolower((string) $parts['host']);
        $rawPath = (string) ($parts['path'] ?? '/');
        $segments = array_values(array_filter(explode('/', $rawPath), static fn (string $s): bool => $s !== ''));
        $normalized = [];
        foreach ($segments as $seg) {
            $decoded = rawurldecode($seg);
            if (
                preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $decoded) === 1
                || preg_match('/^\d+$/', $decoded) === 1
                || preg_match('/^[^@\s\/]+@[^@\s\/]+\.[^@\s\/]+$/', $decoded) === 1
                || preg_match('/^[A-Za-z0-9_-]{24,}$/', $decoded) === 1
            ) {
                $normalized[] = ':id';
            } else {
                $normalized[] = mb_substr(PiiRedactor::redactText($decoded), 0, 64);
            }
        }
        $path = '/' . implode('/', $normalized);

        return [
            'host' => mb_substr($host, 0, 191),
            'path' => mb_substr($path, 0, 255),
        ];
    }

    /**
     * Resolves step guidance for a live learner context without requiring screenshots.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function resolve(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $channel = strtolower(trim((string) ($input['channel'] ?? 'web'))) === CopilotStepSignatureEntity::CHANNEL_DESKTOP
            ? CopilotStepSignatureEntity::CHANNEL_DESKTOP
            : CopilotStepSignatureEntity::CHANNEL_WEB;

        $requiredFeature = $channel === CopilotStepSignatureEntity::CHANNEL_DESKTOP
            ? PlanEntitlements::FEATURE_COPILOT_DESKTOP
            : PlanEntitlements::FEATURE_COPILOT_WEB;
        $this->entitlements->assertEnabled($workspace, $requiredFeature);

        // Lot 16, PR 16.3: Central strict guard on explicit visual capture across ALL channels & entry points.
        if (!empty($input['visual_capture_explicit'])) {
            if ($channel !== CopilotStepSignatureEntity::CHANNEL_DESKTOP || !$workspace->isCopilotDesktopVisualOptIn()) {
                throw new VisualCaptureNotEnabledException(
                    $channel !== CopilotStepSignatureEntity::CHANNEL_DESKTOP
                        ? 'La capture visuelle n’est jamais autorisée sur le canal Web.'
                        : 'La capture visuelle sur clic explicite n’est pas activée pour votre entreprise.',
                );
            }
        }

        $urlNorm = self::normalizeUrl(is_string($input['url'] ?? null) ? $input['url'] : null);
        $processName = is_string($input['process_name'] ?? null) && trim($input['process_name']) !== ''
            ? mb_substr(strtolower(trim($input['process_name'])), 0, 120)
            : null;
        $windowTitle = is_string($input['window_title'] ?? null) && trim($input['window_title']) !== ''
            ? mb_substr(trim($input['window_title']), 0, 255)
            : null;
        $query = is_string($input['query'] ?? null) ? trim($input['query']) : '';
        $domHint = is_string($input['dom_hint'] ?? null) ? trim($input['dom_hint']) : '';
        $stuck = !empty($input['stuck']);

        if ($urlNorm['host'] === null && $processName === null && $windowTitle === null && $query === '') {
            throw new InvalidArgumentException('Un contexte (URL, fenêtre, processus ou question) est requis.');
        }

        // Lot 16, PR 16.2: Enforce enterprise domain allowlist when configured on web channel
        if ($channel === CopilotStepSignatureEntity::CHANNEL_WEB && $urlNorm['host'] !== null) {
            $allowedDomains = $workspace->getCopilotAllowedDomains();
            if ($allowedDomains !== [] && !CopilotDomainPolicy::isHostAllowed($urlNorm['host'], $allowedDomains)) {
                return [
                    'resolved' => false,
                    'source' => 'domain_not_allowed',
                    'channel' => $channel,
                    'steps' => [],
                    'knowledge_hits' => [],
                    'message' => 'Ce domaine ne figure pas dans la liste des outils autorisés par votre entreprise.',
                ];
            }
        }

        // 1. Deterministic matching on workspace `copilot_step_signature`
        $matchedSteps = $this->matchSignatures(
            $workspace,
            $channel,
            $urlNorm['host'],
            $urlNorm['path'],
            $processName,
            $windowTitle,
            $query !== '' ? $query : $domHint,
        );

        if ($matchedSteps !== []) {
            $outSteps = [];
            foreach ($matchedSteps as $sig) {
                $sig->recordHit($stuck);
                $outSteps[] = [
                    'signature_id' => (string) $sig->getId()->getValue(),
                    'step_index' => $sig->getStepIndex(),
                    'step_label' => ProviderNames::hide($sig->getStepLabel()),
                    'instruction' => ProviderNames::hide($sig->getInstruction()),
                    'dom_selector' => $sig->getDomSelector(),
                    'training_request_id' => $sig->getTrainingRequestId(),
                    'course_id' => $sig->getCourseId(),
                    'channel' => $sig->getChannel(),
                ];
            }
            $this->em->flush();

            return [
                'resolved' => true,
                'source' => 'step_signature',
                'channel' => $channel,
                'steps' => $outSteps,
                'knowledge_hits' => [],
            ];
        }

        // 2. Verified fallback on `WorkspaceKnowledge` (ONLY active, learner_visible=1 items & published SOPs)
        $searchQuery = $query !== '' ? $query : trim(($windowTitle ?? '') . ' ' . ($domHint !== '' ? $domHint : ($urlNorm['path'] ?? '')));
        if ($searchQuery !== '' && $searchQuery !== '/') {
            $visibleIds = $this->learnerVisibleItemIds($workspace);
            if ($visibleIds !== []) {
                $kb = $this->knowledge->search($workspace, $searchQuery, null, ['kind' => 'all', 'item_ids' => $visibleIds], 4);
                $chunks = $kb['chunks'];
                if ($chunks !== []) {
                    $hits = array_map(static fn(array $c): array => [
                        'title' => ProviderNames::hide((string) ($c['title'] ?? $c['item_title'] ?? '')),
                        'excerpt' => ProviderNames::hide((string) ($c['text'] ?? $c['content'] ?? '')),
                        'kind' => (string) ($c['kind'] ?? 'knowledge'),
                    ], array_slice($chunks, 0, 4));

                    return [
                        'resolved' => true,
                        'source' => 'knowledge',
                        'channel' => $channel,
                        'steps' => [],
                        'knowledge_hits' => $hits,
                    ];
                }
            }
        }

        // 3. Unanswered -> record or bump `copilot_unanswered_gap` for creators
        $gapText = $query !== ''
            ? $query
            : ($windowTitle ?? ($urlNorm['host'] !== null ? trim($urlNorm['host'] . ($urlNorm['path'] ?? '')) : ($processName ?? 'Question sans réponse')));

        $gap = $this->recordUnansweredGap(
            $workspace,
            $user,
            $channel,
            $gapText,
            $urlNorm['host'],
            $urlNorm['path'],
            $processName,
            $windowTitle,
        );

        return [
            'resolved' => false,
            'source' => 'unanswered',
            'channel' => $channel,
            'gap_id' => (string) $gap->getId()->getValue(),
            'steps' => [],
            'knowledge_hits' => [],
            'message' => 'Aucune procédure vérifiée ne couvre encore cet écran. Votre demande a été transmise aux créateurs.',
        ];
    }

    /**
     * Lot 16, PR 16.2: Strict browser-extension entry point.
     * Requires a non-empty enterprise domain allowlist AND a matching URL host (never runs on
     * unapproved domains, even if the allowlist is not yet configured).
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function resolveForExtension(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB);

        $urlNorm = self::normalizeUrl(is_string($input['url'] ?? null) ? $input['url'] : null);
        $allowedDomains = $workspace->getCopilotAllowedDomains();
        if ($urlNorm['host'] === null || $allowedDomains === [] || !CopilotDomainPolicy::isHostAllowed($urlNorm['host'], $allowedDomains)) {
            return [
                'resolved' => false,
                'source' => 'domain_not_allowed',
                'channel' => CopilotStepSignatureEntity::CHANNEL_WEB,
                'steps' => [],
                'knowledge_hits' => [],
                'message' => $allowedDomains === []
                    ? 'Aucun domaine métier n’est encore autorisé par votre entreprise. Demandez à un administrateur d’ajouter vos outils dans DemoBox.'
                    : 'Ce domaine ne figure pas dans la liste des outils autorisés par votre entreprise.',
            ];
        }

        $input['channel'] = CopilotStepSignatureEntity::CHANNEL_WEB;

        return $this->resolve($workspace, $user, $input);
    }

    /**
     * Lot 16, PR 16.1: Idempotently indexes steps from a Cloud Capture or Windows guide
     * into `copilot_step_signature` (normalized URL without PII + redacted labels/instructions).
     *
     * @param array<string,mixed> $guide
     */
    public function indexFromGuide(
        WorkspaceEntity $workspace,
        array $guide,
        ?string $trainingRequestId = null,
        ?string $courseId = null,
        string $channel = CopilotStepSignatureEntity::CHANNEL_WEB,
    ): int {
        $steps = is_array($guide['steps'] ?? null) ? $guide['steps'] : (is_array($guide['etapes'] ?? null) ? $guide['etapes'] : []);
        if ($steps === []) {
            return 0;
        }

        // Remove previous signatures for this trainingRequestId to stay idempotent on re-runs
        if ($trainingRequestId !== null && Uuid::isValid($trainingRequestId)) {
            $this->em->getConnection()->executeStatement(
                'DELETE FROM copilot_step_signature WHERE workspace_id = ? AND training_request_id = ?',
                [$workspace->getId()->getValue()->getBytes(), Uuid::fromString($trainingRequestId)->getBytes()],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
        }

        $managedWorkspace = $this->em->contains($workspace)
            ? $workspace
            : ($this->em->find(WorkspaceEntity::class, $workspace->getId()->getValue()) ?? $workspace);

        $fallbackUrl = is_string($guide['url'] ?? null) ? $guide['url'] : null;
        $indexed = 0;
        foreach (array_values($steps) as $i => $step) {
            if (!is_array($step)) {
                continue;
            }
            $stepIndex = isset($step['step_index']) && is_numeric($step['step_index'])
                ? max(1, (int) $step['step_index'] + 1)
                : ($i + 1);
            $rawLabel = trim((string) ($step['label'] ?? $step['cible'] ?? $step['title'] ?? ''));
            $rawInstruction = trim((string) ($step['instruction'] ?? $step['attendu'] ?? $rawLabel));
            if ($rawLabel === '' && $rawInstruction === '') {
                continue;
            }
            $label = ProviderNames::hide(PiiRedactor::redactText($rawLabel !== '' ? $rawLabel : "Étape {$stepIndex}"));
            $instruction = ProviderNames::hide(PiiRedactor::redactText($rawInstruction !== '' ? $rawInstruction : $label));
            $urlNorm = self::normalizeUrl(is_string($step['url'] ?? null) ? $step['url'] : $fallbackUrl);
            $selector = is_string($step['selector'] ?? null) && trim($step['selector']) !== '' ? trim($step['selector']) : null;
            $processName = is_string($step['process_name'] ?? null) ? trim($step['process_name']) : null;
            $windowTitle = is_string($step['window_title'] ?? null) ? PiiRedactor::redactText(trim($step['window_title'])) : null;

            $sig = new CopilotStepSignatureEntity(
                $managedWorkspace,
                $stepIndex,
                $label,
                $instruction,
                $channel,
                $urlNorm['host'],
                $urlNorm['path'],
                $processName,
                $windowTitle,
                $selector,
                $trainingRequestId !== null && Uuid::isValid($trainingRequestId) ? $trainingRequestId : null,
                $courseId !== null && Uuid::isValid($courseId) ? $courseId : null,
            );
            $this->em->persist($sig);
            $indexed++;
        }

        if ($indexed > 0) {
            $this->em->flush();
        }

        return $indexed;
    }

    /**
     * Records learner step feedback (C6: friction vs completed) for a step signature in this workspace,
     * strictly enforcing plan entitlements (`FEATURE_COPILOT_WEB` / `FEATURE_COPILOT_DESKTOP`).
     */
    public function recordStepFeedback(WorkspaceEntity $workspace, string $signatureId, bool $stuck): bool
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB);

        /** @var list<CopilotStepSignatureEntity> $all */
        $all = $this->em->getRepository(CopilotStepSignatureEntity::class)->findBy(['workspace' => $workspace]);
        foreach ($all as $sig) {
            if ((string) $sig->getId()->getValue() === $signatureId) {
                if ($sig->getChannel() === CopilotStepSignatureEntity::CHANNEL_DESKTOP) {
                    $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_COPILOT_DESKTOP);
                }
                if ($stuck) {
                    $sig->recordFriction();
                } else {
                    $sig->recordHit(false);
                }
                $this->em->flush();

                return true;
            }
        }

        return false;
    }

    /**
     * Returns C6 Copilot analytics & unanswered gaps for workspace creators/admins.
     *
     * @return array<string,mixed>
     */
    public function insights(WorkspaceEntity $workspace): array
    {
        $entitledWeb = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB);
        $entitledDesktop = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_DESKTOP);

        /** @var list<CopilotStepSignatureEntity> $signatures */
        $signatures = $this->em->getRepository(CopilotStepSignatureEntity::class)->findBy(
            ['workspace' => $workspace],
            ['frictionCount' => 'DESC', 'hitsCount' => 'DESC'],
        );

        /** @var list<CopilotUnansweredGapEntity> $gaps */
        $gaps = $this->em->getRepository(CopilotUnansweredGapEntity::class)->findBy(
            ['workspace' => $workspace, 'status' => CopilotUnansweredGapEntity::STATUS_OPEN],
            ['occurrences' => 'DESC', 'lastSeenAt' => 'DESC'],
        );

        $totalHits = 0;
        $totalFrictions = 0;
        $frictionSteps = [];
        foreach ($signatures as $sig) {
            $totalHits += $sig->getHitsCount();
            $totalFrictions += $sig->getFrictionCount();
            $rate = $sig->getHitsCount() > 0
                ? (int) round(($sig->getFrictionCount() / $sig->getHitsCount()) * 100)
                : 0;
            $frictionSteps[] = [
                'id' => (string) $sig->getId()->getValue(),
                'step_index' => $sig->getStepIndex(),
                'step_label' => ProviderNames::hide($sig->getStepLabel()),
                'channel' => $sig->getChannel(),
                'context' => $sig->getChannel() === CopilotStepSignatureEntity::CHANNEL_DESKTOP
                    ? ($sig->getProcessName() ?? $sig->getWindowTitlePattern() ?? '')
                    : trim(($sig->getUrlHost() ?? '') . ($sig->getUrlPathPattern() ?? '')),
                'hits_count' => $sig->getHitsCount(),
                'friction_count' => $sig->getFrictionCount(),
                'friction_rate' => $rate,
            ];
        }

        $totalGapOccurrences = 0;
        $openGaps = [];
        foreach ($gaps as $gap) {
            $totalGapOccurrences += $gap->getOccurrences();
            $openGaps[] = [
                'id' => (string) $gap->getId()->getValue(),
                'query_text' => ProviderNames::hide($gap->getQueryText()),
                'channel' => $gap->getChannel(),
                'context' => $gap->getChannel() === CopilotStepSignatureEntity::CHANNEL_DESKTOP
                    ? ($gap->getProcessName() ?? $gap->getWindowTitle() ?? '')
                    : trim(($gap->getUrlHost() ?? '') . ($gap->getUrlPath() ?? '')),
                'occurrences' => $gap->getOccurrences(),
                'last_seen_at' => $gap->getLastSeenAt()->getTimestamp(),
            ];
        }

        $totalRequests = $totalHits + $totalGapOccurrences;
        $coverageRate = $totalRequests > 0 ? (int) round(($totalHits / $totalRequests) * 100) : null;

        return [
            'entitled_web' => $entitledWeb,
            'entitled_desktop' => $entitledDesktop,
            'kpis' => [
                'total_hits' => $totalHits,
                'total_frictions' => $totalFrictions,
                'coverage_rate' => $coverageRate,
                'open_gaps_count' => count($openGaps),
                'signatures_count' => count($signatures),
            ],
            'friction_steps' => array_slice($frictionSteps, 0, 20),
            'unanswered_gaps' => array_slice($openGaps, 0, 25),
        ];
    }

    public function dismissGap(WorkspaceEntity $workspace, string $gapId): bool
    {
        $gap = $this->findGap($workspace, $gapId);
        if ($gap === null) {
            return false;
        }
        $gap->dismiss();
        $this->em->flush();

        return true;
    }

    /**
     * Converts an open unanswered Copilot gap into a `TrainingRequestStatus::DRAFT` tutorial request.
     * Idempotent: refuses re-conversion if the gap is no longer `open`.
     *
     * @return array{training_request_id:string,status:string}|null
     */
    public function convertGapToDraft(WorkspaceEntity $workspace, UserEntity $actor, string $gapId): ?array
    {
        $gap = $this->findGap($workspace, $gapId);
        if ($gap === null) {
            return null;
        }
        if ($gap->getStatus() !== CopilotUnansweredGapEntity::STATUS_OPEN) {
            throw new InvalidArgumentException('Cette question sans réponse a déjà été traitée.');
        }

        $hasWebHost = $gap->getChannel() === CopilotStepSignatureEntity::CHANNEL_WEB && $gap->getUrlHost() !== null;
        $software = $hasWebHost ? TrainingSoftware::WEB : TrainingSoftware::APPLICATION;
        $url = $hasWebHost
            ? 'https://' . $gap->getUrlHost() . ($gap->getUrlPath() ?? '/')
            : null;
        $application = $hasWebHost
            ? null
            : ($gap->getProcessName() ?? ($gap->getChannel() === CopilotStepSignatureEntity::CHANNEL_WEB ? 'Application web' : 'Application'));

        $req = $this->trainingRequests->create(
            $workspace,
            $actor,
            $gap->getQueryText(),
            $software,
            $url,
            $application,
            draft: true,
        );
        $gap->markConverted();
        $this->em->flush();

        return [
            'training_request_id' => (string) $req->getId()->getValue(),
            'status' => $req->getStatus()->value,
        ];
    }

    /**
     * @return list<CopilotStepSignatureEntity>
     */
    private function matchSignatures(
        WorkspaceEntity $workspace,
        string $channel,
        ?string $urlHost,
        ?string $urlPath,
        ?string $processName,
        ?string $windowTitle,
        string $hintText,
    ): array {
        /** @var list<CopilotStepSignatureEntity> $candidates */
        $candidates = $this->em->getRepository(CopilotStepSignatureEntity::class)->findBy([
            'workspace' => $workspace,
            'channel' => $channel,
        ]);

        $scored = [];
        $hintLower = mb_strtolower($hintText);
        $windowLower = mb_strtolower((string) $windowTitle);

        foreach ($candidates as $sig) {
            $score = 0;
            if ($channel === CopilotStepSignatureEntity::CHANNEL_WEB) {
                if ($urlHost === null || $sig->getUrlHost() === null || $sig->getUrlHost() !== $urlHost) {
                    continue;
                }
                $score += 10;
                $pat = $sig->getUrlPathPattern();
                if ($pat !== null && $urlPath !== null) {
                    if ($pat === $urlPath) {
                        $score += 20;
                    } elseif (str_starts_with($urlPath, rtrim($pat, '/'))) {
                        $score += 10;
                    } else {
                        continue;
                    }
                }
            } else {
                $procMatch = $processName !== null && $sig->getProcessName() !== null && $sig->getProcessName() === $processName;
                $titlePat = $sig->getWindowTitlePattern();
                $titleMatch = $titlePat !== null && $windowLower !== '' && str_contains($windowLower, mb_strtolower($titlePat));
                if (!$procMatch && !$titleMatch) {
                    continue;
                }
                if ($procMatch) {
                    $score += 15;
                }
                if ($titleMatch) {
                    $score += 15;
                }
            }

            if ($hintLower !== '') {
                $hay = mb_strtolower($sig->getStepLabel() . ' ' . $sig->getInstruction());
                foreach (array_filter(preg_split('/\s+/', $hintLower) ?: []) as $word) {
                    if (mb_strlen($word) >= 3 && str_contains($hay, $word)) {
                        $score += 3;
                    }
                }
            }

            $scored[] = ['score' => $score, 'sig' => $sig];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($b['score'] !== $a['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $a['sig']->getStepIndex() <=> $b['sig']->getStepIndex();
        });

        return array_map(static fn(array $row): CopilotStepSignatureEntity => $row['sig'], array_slice($scored, 0, 8));
    }

    private function recordUnansweredGap(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $channel,
        string $queryText,
        ?string $urlHost,
        ?string $urlPath,
        ?string $processName,
        ?string $windowTitle,
    ): CopilotUnansweredGapEntity {
        $cleanQuery = mb_substr(PiiRedactor::redactText(trim($queryText)), 0, 500);
        $cleanUrlPath = $urlPath !== null ? mb_substr(PiiRedactor::redactText($urlPath), 0, 255) : null;
        $cleanWindowTitle = $windowTitle !== null ? mb_substr(PiiRedactor::redactText(trim($windowTitle)), 0, 255) : null;
        /** @var list<CopilotUnansweredGapEntity> $existing */
        $existing = $this->em->getRepository(CopilotUnansweredGapEntity::class)->findBy([
            'workspace' => $workspace,
            'status' => CopilotUnansweredGapEntity::STATUS_OPEN,
            'channel' => $channel,
        ]);

        foreach ($existing as $gap) {
            if (
                mb_strtolower($gap->getQueryText()) === mb_strtolower($cleanQuery)
                && $gap->getUrlHost() === $urlHost
                && $gap->getProcessName() === $processName
            ) {
                $gap->bump();
                $this->em->flush();

                return $gap;
            }
        }

        $gap = new CopilotUnansweredGapEntity(
            $workspace,
            $user,
            $channel,
            $cleanQuery,
            $urlHost,
            $cleanUrlPath,
            $processName,
            $cleanWindowTitle,
        );
        $this->em->persist($gap);
        $this->em->flush();

        return $gap;
    }

    /**
     * Returns UUID strings of `kb_item` rows that are strictly active, `learner_visible = 1`,
     * and published (for SOPs, `published_version > 0`) in this workspace.
     *
     * @return list<string>
     */
    private function learnerVisibleItemIds(WorkspaceEntity $workspace): array
    {
        $rows = $this->em->getConnection()->fetchFirstColumn(
            "SELECT id FROM kb_item WHERE workspace_id = ? AND active = 1 AND learner_visible = 1 AND (kind <> 'sop' OR published_version > 0)",
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        $ids = [];
        foreach ($rows as $raw) {
            if (is_string($raw) && strlen($raw) === 16) {
                $ids[] = Uuid::fromBytes($raw)->toString();
            }
        }

        return $ids;
    }

    private function findGap(WorkspaceEntity $workspace, string $gapId): ?CopilotUnansweredGapEntity
    {
        /** @var list<CopilotUnansweredGapEntity> $all */
        $all = $this->em->getRepository(CopilotUnansweredGapEntity::class)->findBy(['workspace' => $workspace]);
        foreach ($all as $gap) {
            if ((string) $gap->getId()->getValue() === $gapId) {
                return $gap;
            }
        }

        return null;
    }
}

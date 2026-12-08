<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Application\TrainingRequests;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Assistant\Domain\Entities\CopilotStepSignatureEntity;
use Assistant\Domain\Entities\CopilotUnansweredGapEntity;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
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
        $path = (string) ($parts['path'] ?? '/');
        $path = preg_replace(
            '#[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}#',
            ':id',
            $path,
        ) ?? $path;
        $path = preg_replace('#/\d+(?=/|$)#', '/:id', $path) ?? $path;
        $path = '/' . trim($path, '/');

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

        // 2. Verified fallback on `WorkspaceKnowledge` (published company KB & SOPs only)
        $searchQuery = $query !== '' ? $query : trim(($windowTitle ?? '') . ' ' . ($domHint !== '' ? $domHint : ($urlNorm['path'] ?? '')));
        if ($searchQuery !== '' && $searchQuery !== '/') {
            $kb = $this->knowledge->search($workspace, $searchQuery, ['kind' => 'all'], 4);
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
     * Records learner step feedback (C6: friction vs completed) for a step signature in this workspace.
     */
    public function recordStepFeedback(WorkspaceEntity $workspace, string $signatureId, bool $stuck): bool
    {
        /** @var list<CopilotStepSignatureEntity> $all */
        $all = $this->em->getRepository(CopilotStepSignatureEntity::class)->findBy(['workspace' => $workspace]);
        foreach ($all as $sig) {
            if ((string) $sig->getId()->getValue() === $signatureId) {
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
     * Converts an unanswered Copilot gap into a `TrainingRequestStatus::DRAFT` tutorial request.
     *
     * @return array{training_request_id:string,status:string}|null
     */
    public function convertGapToDraft(WorkspaceEntity $workspace, UserEntity $actor, string $gapId): ?array
    {
        $gap = $this->findGap($workspace, $gapId);
        if ($gap === null) {
            return null;
        }
        $isDesktop = $gap->getChannel() === CopilotStepSignatureEntity::CHANNEL_DESKTOP;
        $software = $isDesktop ? TrainingSoftware::APPLICATION : TrainingSoftware::WEB;
        $url = !$isDesktop && $gap->getUrlHost() !== null
            ? 'https://' . $gap->getUrlHost() . ($gap->getUrlPath() ?? '/')
            : (!$isDesktop ? 'https://app.example.com' : null);
        $application = $isDesktop ? ($gap->getProcessName() ?? 'Application') : null;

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
        $cleanQuery = mb_substr(trim($queryText), 0, 500);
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
            $urlPath,
            $processName,
            $windowTitle,
        );
        $this->em->persist($gap);
        $this->em->flush();

        return $gap;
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

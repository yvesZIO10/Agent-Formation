<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Assistant\Application\CopilotResolver;
use Assistant\Domain\Entities\CopilotStepSignatureEntity;
use Agent\Infrastructure\MediaStore;
use Ai\Application\AgentLimits;
use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Conversation\Application\EngagingGesture;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\DemoBrowserClient;
use Learning\Application\SimulationBuilder;
use RuntimeException;
use Shared\Domain\PiiRedactor;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 12, PR 12.2: Orchestrates Cloud Capture Web runs (`explore`, `rehearse`, `record`)
 * against `demo-browser` using a workspace's encrypted `CloudBrowserSessionEntity`.
 *
 * - Enforces `PlanEntitlements::FEATURE_CLOUD_CAPTURE` and strict `workspace_id` isolation.
 * - Decrypts `storageState` only in memory for the single run; never logs or persists cookies.
 * - Issues workspace-scoped presigned S3/R2 PUT URLs in `record` mode so `demo-browser`
 *   uploads MP4 + poster directly without holding bucket credentials.
 * - Detects expired sessions (`auth_required: true`), marks the session `needs_reauth`,
 *   and triggers C18 pause on the linked `TrainingRequestEntity` when active.
 */
final class CloudCaptureRunner
{
    public const MODE_EXPLORE = 'explore';
    public const MODE_REHEARSE = 'rehearse';
    public const MODE_RECORD = 'record';

    private const ALLOWED_MODES = [
        self::MODE_EXPLORE,
        self::MODE_REHEARSE,
        self::MODE_RECORD,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private CloudBrowserSessions $sessions,
        private DemoBrowserClient $browser,
        private MediaStore $mediaStore,
        private PlanEntitlements $entitlements,
        private SecurityAuditTrail $audit,
        private Credits $credits,
        private CreditMeter $meter,
        private ?SimulationBuilder $simulationBuilder = null,
        private ?CopilotResolver $copilotResolver = null,
        private ?AgentLimits $limits = null,
    ) {
    }

    /**
     * @param array{
     *   url?: string,
     *   steps?: list<array<string,mixed>>,
     *   width?: int,
     *   height?: int,
     *   fps?: int,
     *   max_duration_ms?: int,
     *   capture_before_screenshots?: bool,
     *   public_upload?: bool,
     * } $options
     * @return array<string,mixed>
     */
    public function run(
        WorkspaceEntity $workspace,
        CloudBrowserSessionEntity $session,
        string $mode,
        array $options = [],
        ?TrainingRequestEntity $request = null,
        ?UserEntity $actor = null,
    ): array {
        $normalizedMode = strtolower(trim($mode));
        if (!in_array($normalizedMode, self::ALLOWED_MODES, true)) {
            throw new InvalidArgumentException('Mode de capture invalide (explore, rehearse ou record attendu).');
        }

        if (!$session->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Session navigateur cloud introuvable dans cet espace.');
        }

        if ($request !== null && !$request->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Demande de formation introuvable dans cet espace.');
        }

        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_CLOUD_CAPTURE);
        $this->limits?->assertRunning($workspace->getId());

        // Lot 12, PR 12.3 (Brief C13): Enforce monthly discovery quota on Standard tier.
        $quota = $this->sessions->quotaForWorkspace($workspace);
        if ($quota['monthly_limit'] !== null && ($quota['remaining'] ?? 0) <= 0) {
            throw new FeatureNotIncludedException(
                PlanEntitlements::FEATURE_CLOUD_CAPTURE,
                PlanEntitlements::TIER_PRO,
                sprintf(
                    'Votre quota découverte Cloud Capture (%d captures / 30 jours sur le forfait Standard) est atteint. Passez au forfait Pro pour des captures cloud illimitées.',
                    $quota['monthly_limit'],
                ),
            );
        }

        // Unified Credits pre-check (throws InsufficientCreditsException for credits_exhausted or member_credit_cap).
        $this->credits->assertCanConsume($workspace, null, $actor?->getId());

        $targetUrl = trim((string) ($options['url'] ?? $request?->getUrl() ?? $session->getTargetUrl()));
        if ($targetUrl === '') {
            $targetUrl = $session->getTargetUrl();
        }
        $targetDomain = CloudBrowserSessions::extractDomain($targetUrl);

        $storageState = $this->sessions->decryptState($session);

        $steps = isset($options['steps'])
            ? array_values($options['steps'])
            : self::extractStepsFromRequest($request);
        $planned = count($steps);
        if ($normalizedMode !== self::MODE_RECORD) {
            // The step that nothing undoes is made by the film only, once its creator has validated it. Here its button is
            // looked for, never pressed; the browser stops by itself before any other that engages.
            $last = array_find_key($steps, static fn(mixed $step): bool => is_array($step) && (($step['irreversible'] ?? false) === true
                || (($step['action'] ?? '') === 'navigate' && EngagingGesture::address((string) ($step['url'] ?? '')))));
            if ($last !== null) {
                $look = str_ends_with((string) ($steps[$last]['action'] ?? ''), 'click') ? 'hover' : 'wait';
                $steps = [...array_slice($steps, 0, $last), ['action' => $look, 'irreversible' => true] + $steps[$last]];
            }
        }

        $allowedDomains = array_values(array_unique([$session->getDomain(), $targetDomain]));

        $autoPiiBlur = $workspace->isAutoPiiBlur()
            && $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_PII_AUTO_BLUR);

        $payload = [
            'mode' => $normalizedMode,
            'url' => $targetUrl,
            'allowed_domains' => $allowedDomains,
            'storage_state' => $storageState,
            'steps' => $steps,
            'width' => isset($options['width']) ? (int) $options['width'] : 1280,
            'height' => isset($options['height']) ? (int) $options['height'] : 720,
            'fps' => isset($options['fps']) ? (int) $options['fps'] : 30,
            'max_duration_ms' => isset($options['max_duration_ms']) ? (int) $options['max_duration_ms'] : 90_000,
            'capture_before_screenshots' => $options['capture_before_screenshots'] ?? ($normalizedMode === self::MODE_RECORD),
            'expect_authenticated' => true,
            'auto_pii_blur' => $autoPiiBlur,
            'engaging' => EngagingGesture::words(),
        ];

        $runId = (string) new Id();
        $wsId = $workspace->getId()->getValue()->toString();
        $runPrefix = "media/{$wsId}/cloud-captures/{$runId}";
        $videoKey = null;
        $posterKey = null;
        $cursorKey = null;
        if ($normalizedMode === self::MODE_RECORD && $this->mediaStore->isConfigured()) {
            // Stored under `media/{workspaceId}/...` so PurgeWorkspaceStorage & MediaPrivacyEraser clean it up automatically.
            $videoKey = "{$runPrefix}/video.mp4";
            $posterKey = "{$runPrefix}/poster.png";
            $cursorKey = "{$runPrefix}/video.mp4.cursor.json";
            $usePublic = (bool) ($options['public_upload'] ?? false);
            $payload['upload_url'] = $this->mediaStore->putUrl($videoKey, 900, $usePublic);
            $payload['poster_upload_url'] = $this->mediaStore->putUrl($posterKey, 900, $usePublic);
            $payload['cursor_upload_url'] = $this->mediaStore->putUrl($cursorKey, 900, $usePublic);
            $payload['openscreen_cursor'] = true;
            $payload['include_inline_media'] = false;
        }

        $startedAt = microtime(true);
        try {
            $raw = $this->browser->runCloudCapture($payload);
        } catch (RuntimeException $e) {
            throw new RuntimeException(ProviderNames::hide($e->getMessage()), 502, $e);
        }
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        $guide = self::sanitizeGuide(is_array($raw['guide'] ?? null) ? $raw['guide'] : []);
        if ($normalizedMode !== self::MODE_RECORD && is_array($guide['steps'] ?? null)) {
            // Never leak raw base64 screenshots into explore/rehearse responses (can blow past 200k tokens in chat).
            foreach ($guide['steps'] as $idx => $gStep) {
                if (is_array($gStep)) {
                    unset($guide['steps'][$idx]['before_screenshot_base64']);
                }
            }
        }
        if ($autoPiiBlur) {
            $guide = PiiRedactor::redactGuide($guide);
        }

        if (($raw['auth_required'] ?? false) === true) {
            $session->markNeedsReauth();
            $stepIndex = isset($raw['step_index']) ? (int) $raw['step_index'] : 0;
            $stepLabel = is_string($raw['step_label'] ?? null) ? $raw['step_label'] : null;
            $reason = ProviderNames::hide(
                is_string($raw['reason'] ?? null) && $raw['reason'] !== ''
                    ? $raw['reason']
                    : 'La session web cloud a expiré. Reconnectez le site pour reprendre.',
            );

            $paused = false;
            if ($request !== null) {
                $paused = $request->pauseForHuman(
                    'needs_decision',
                    $reason,
                    $stepIndex,
                    $stepLabel,
                    ['Reconnecter la session cloud', 'Annuler la capture'],
                );
            }

            $this->em->flush();

            $this->audit->recordBestEffort(
                'cloud_capture.auth_required',
                'failure',
                $actor !== null ? 'user' : 'system',
                $actor !== null ? (string) $actor->getId() : 'cloud-capture',
                'cloud_browser_session',
                (string) $session->getId(),
                (string) $workspace->getId(),
                [
                    'mode' => $normalizedMode,
                    'domain' => $session->getDomain(),
                    'step_index' => $stepIndex,
                    'request_paused' => $paused,
                ],
            );

            return [
                'ok' => false,
                'auth_required' => true,
                'mode' => $normalizedMode,
                'step_index' => $stepIndex,
                'step_label' => $stepLabel,
                'reason' => $reason,
                'request_paused' => $paused,
                'session' => CloudBrowserSessions::view($session),
                'guide' => $guide,
            ];
        }

        if (($raw['ok'] ?? true) === false) {
            $failedStepIndex = isset($raw['failed_step_index']) ? (int) $raw['failed_step_index'] : null;
            $failedStepLabel = is_string($raw['failed_step_label'] ?? null) ? ProviderNames::hide($raw['failed_step_label']) : null;
            $reason = ProviderNames::hide(
                is_string($raw['reason'] ?? null) && $raw['reason'] !== ''
                    ? $raw['reason']
                    : 'Une étape de capture n’a pas pu être exécutée.',
            );

            $session->markUsed();
            $this->em->flush();

            $this->audit->recordBestEffort(
                'cloud_capture.step_failed',
                'failure',
                $actor !== null ? 'user' : 'system',
                $actor !== null ? (string) $actor->getId() : 'cloud-capture',
                'cloud_browser_session',
                (string) $session->getId(),
                (string) $workspace->getId(),
                [
                    'mode' => $normalizedMode,
                    'domain' => $session->getDomain(),
                    'failed_step_index' => $failedStepIndex,
                ],
            );

            return [
                'ok' => false,
                'auth_required' => false,
                'mode' => $normalizedMode,
                'failed_step_index' => $failedStepIndex,
                'failed_step_label' => $failedStepLabel,
                'reason' => $reason,
                'final_url' => is_string($raw['url'] ?? null) ? $raw['url'] : $targetUrl,
                'guide' => $guide,
                'session' => CloudBrowserSessions::view($session),
            ];
        }

        $session->markUsed();
        $this->em->flush();

        // Unified Credits metering on `browser:cloud_capture:minute`.
        $billableMs = isset($raw['duration_ms']) && is_numeric($raw['duration_ms']) && (int) $raw['duration_ms'] > 0
            ? (int) $raw['duration_ms']
            : max(1000, $elapsedMs);
        $minFloor = $normalizedMode === self::MODE_RECORD ? 0.25 : 0.1;
        $billableMinutes = max($minFloor, round($billableMs / 60_000, 4));
        $creditsCharged = $this->meter->charge(
            'browser',
            ['browser:cloud_capture:minute' => $billableMinutes],
            (string) $session->getId(),
            $workspace,
            $actor,
        );

        $uploaded = (bool) ($raw['uploaded'] ?? false);
        $stepCount = is_array($guide['steps'] ?? null) ? count($guide['steps']) : 0;

        $this->audit->recordBestEffort(
            'cloud_capture.completed',
            'success',
            $actor !== null ? 'user' : 'system',
            $actor !== null ? (string) $actor->getId() : 'cloud-capture',
            'cloud_browser_session',
            (string) $session->getId(),
            (string) $workspace->getId(),
            [
                'mode' => $normalizedMode,
                'domain' => $session->getDomain(),
                'step_count' => $stepCount,
                'uploaded' => $uploaded,
                'video_key' => $uploaded ? $videoKey : null,
                'credits_charged' => $creditsCharged,
            ],
        );

        $simulationManifest = null;
        $assetId = null;
        $assetProcessing = false;
        if ($normalizedMode === self::MODE_RECORD && $this->simulationBuilder !== null) {
            $simulationManifest = $this->simulationBuilder->buildFromCloudGuide(
                $workspace,
                $guide,
                $runPrefix,
                $request,
            );
            $this->copilotResolver?->indexFromGuide(
                $workspace,
                $guide,
                $request !== null ? (string) $request->getId()->getValue() : null,
                null,
                CopilotStepSignatureEntity::CHANNEL_WEB,
            );

            // Replace raw `before_screenshot_base64` with S3/R2 `before_image_key` in returned `$guide`.
            if (is_array($guide['steps'] ?? null) && is_array($simulationManifest['steps'] ?? null)) {
                foreach ($guide['steps'] as $idx => $gStep) {
                    if (!is_array($gStep)) {
                        continue;
                    }
                    $mStep = $simulationManifest['steps'][$idx] ?? null;
                    if (is_array($mStep) && is_string($mStep['before_image_key'] ?? null)) {
                        $guide['steps'][$idx]['before_image_key'] = $mStep['before_image_key'];
                        unset($guide['steps'][$idx]['before_screenshot_base64']);
                    }
                }
            }

            // Persist the Cloud Capture MediaAsset + Mirror N1 simulation manifest when linked to a request.
            // Copy the uploaded MP4 to `$cloudAsset->sourceKey()` with its real SHA-256 and leave status=PROCESSING
            // so `media-worker` transcodes encrypted HLS, poster, thumbnails, MP4 download, and voice-over cleanly
            // (eliminating 404 / sha256 mismatch errors during montage, preview, and playback).
            if ($request !== null) {
                $durationMs = isset($raw['duration_ms']) && is_numeric($raw['duration_ms'])
                    ? max(1, (int) $raw['duration_ms'])
                    : max(1000, $elapsedMs);
                $sizeBytes = isset($raw['size_bytes']) && is_numeric($raw['size_bytes'])
                    ? max(0, (int) $raw['size_bytes'])
                    : 0;
                $sha256 = is_string($raw['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/i', $raw['sha256']) === 1
                    ? strtolower($raw['sha256'])
                    : null;
                $viewportW = isset($raw['width']) && is_numeric($raw['width']) ? max(1, (int) $raw['width']) : 1280;
                $viewportH = isset($raw['height']) && is_numeric($raw['height']) ? max(1, (int) $raw['height']) : 720;

                $guideStepsList = is_array($guide['steps'] ?? null) ? array_values($guide['steps']) : [];
                $mSteps = is_array($simulationManifest['steps'] ?? null) ? array_values($simulationManifest['steps']) : [];
                $stepCountForCh = max(1, count($mSteps));
                $sliceMs = max(100, (int) floor($durationMs / $stepCountForCh));
                $starts = [];
                for ($idx = 0; $idx < count($mSteps); $idx++) {
                    $gStep = $guideStepsList[$idx] ?? null;
                    $gTs = is_array($gStep) && isset($gStep['timestamp_ms']) && is_numeric($gStep['timestamp_ms'])
                        ? (int) $gStep['timestamp_ms']
                        : ($idx * $sliceMs);
                    $prevStart = $idx > 0 ? $starts[$idx - 1] + 1 : 0;
                    $starts[$idx] = $idx === 0 ? 0 : max($prevStart, min($durationMs - 1, $gTs));
                }

                $chapters = [];
                $capturedSteps = [];
                foreach ($mSteps as $idx => $mStep) {
                    if (!is_array($mStep)) {
                        continue;
                    }
                    $stepNo = $idx + 1;
                    $startMs = $starts[$idx] ?? ($idx * $sliceMs);
                    $endMs = ($idx === count($mSteps) - 1)
                        ? $durationMs
                        : max($startMs + 1, $starts[$idx + 1] ?? min($durationMs, ($idx + 1) * $sliceMs));
                    $clickMs = min($endMs, $startMs + min(400, max(1, (int) floor(($endMs - $startMs) / 2))));
                    $chapters[] = [
                        'step' => $stepNo,
                        'start_ms' => $startMs,
                        'end_ms' => $endMs,
                        'click_ms' => $clickMs,
                    ];

                    $normRect = is_array($mStep['norm_rect'] ?? null) ? $mStep['norm_rect'] : null;
                    $capturedSteps[(string) $stepNo] = array_filter([
                        'point' => $normRect !== null && isset($normRect['cx'], $normRect['cy'])
                            ? [round((float) $normRect['cx'], 4), round((float) $normRect['cy'], 4)]
                            : null,
                        'viewport' => [$viewportW, $viewportH],
                        'action' => is_string($mStep['action'] ?? null) ? $mStep['action'] : null,
                    ], static fn(mixed $v): bool => $v !== null);
                }

                $cloudOutput = array_filter([
                    'source' => 'cloud_capture',
                    'video_key' => $uploaded ? $videoKey : null,
                    'poster_key' => $uploaded ? $posterKey : null,
                ], static fn(mixed $v): bool => $v !== null);

                $cloudAsset = MediaAssetEntity::forCloud(
                    $request,
                    $sizeBytes,
                    $durationMs,
                    $chapters,
                    $cloudOutput,
                    $sha256,
                    needsProcessing: true,
                );
                if ($capturedSteps !== []) {
                    $cloudAsset->captured($capturedSteps);
                }

                $copiedToSource = $uploaded
                    && $videoKey !== null
                    && $sha256 !== null
                    && $sizeBytes > 0
                    && $this->mediaStore->copy($videoKey, $cloudAsset->sourceKey());

                if ($copiedToSource && $cursorKey !== null && ($raw['cursor_uploaded'] ?? false) === true) {
                    $this->mediaStore->copy($cursorKey, $cloudAsset->cursorKey());
                }

                if (!$copiedToSource) {
                    // Offline/unit-test fallback where no live S3 object exists to copy for media-worker.
                    $cloudAsset->ready($cloudOutput, '', $durationMs);
                } else {
                    $assetProcessing = true;
                }

                $simulationManifest['asset_id'] = (string) $cloudAsset->getId();
                $cloudAsset->storeSimulationManifest($simulationManifest);
                $this->em->persist($cloudAsset);
                $this->em->flush();
                $assetId = (string) $cloudAsset->getId();
            }
        }

        return [
            'ok' => true,
            'auth_required' => false,
            'mode' => $normalizedMode,
            'final_url' => is_string($raw['final_url'] ?? null) ? $raw['final_url'] : $targetUrl,
            'title' => is_string($raw['title'] ?? null) ? ProviderNames::hide($raw['title']) : '',
            'width' => isset($raw['width']) ? (int) $raw['width'] : 1280,
            'height' => isset($raw['height']) ? (int) $raw['height'] : 720,
            'duration_ms' => isset($raw['duration_ms']) ? (int) $raw['duration_ms'] : null,
            'size_bytes' => isset($raw['size_bytes']) ? (int) $raw['size_bytes'] : null,
            'uploaded' => $uploaded,
            'video_key' => $uploaded ? $videoKey : null,
            'poster_key' => $uploaded ? $posterKey : null,
            'asset_id' => $assetId,
            'processing' => $assetProcessing,
            'credits_charged' => $creditsCharged,
            'quota' => $this->sessions->quotaForWorkspace($workspace),
            'guide' => $guide,
            'simulation_manifest' => $simulationManifest,
            'discovered_elements' => is_array($raw['discovered_elements'] ?? null) ? $raw['discovered_elements'] : [],
            // What a rehearsal leaves to the film: the step, its name in the scenario, what the page says there.
            'stopped_before' => is_array($raw['stopped_before'] ?? null) ? [
                'step' => (int) ($raw['stopped_before']['step'] ?? 0),
                'label' => mb_substr((string) ($raw['stopped_before']['label'] ?? ''), 0, 180),
                'says' => mb_substr((string) ($raw['stopped_before']['says'] ?? ''), 0, 200),
                'steps_after' => max(0, $planned - (int) ($raw['stopped_before']['step'] ?? 0)),
            ] : null,
            'session' => CloudBrowserSessions::view($session),
        ];
    }

    /**
     * Extracts runnable steps from a `TrainingRequestEntity` scenario when present,
     * translating French scenario steps (`left_click`/`key`, `cible`, `valeur`) into
     * canonical cloud capture steps expected by `demo-browser`.
     *
     * @return list<array<string,mixed>>
     */
    private static function extractStepsFromRequest(?TrainingRequestEntity $request): array
    {
        if ($request === null) {
            return [];
        }
        $scenario = $request->getScenario();
        if (!is_array($scenario)) {
            return [];
        }
        $raw = $scenario['steps'] ?? $scenario['etapes'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $out[] = self::normalizeStepForCloud($item);
        }

        return $out;
    }

    /**
     * Normalizes a single scenario step so both canonical English steps and French
     * `TrainingRequests` steps (`left_click`, `double_click`, `key`, `cible`, `valeur`) execute cleanly.
     *
     * @param array<string,mixed> $step
     * @return array<string,mixed>
     */
    private static function normalizeStepForCloud(array $step): array
    {
        $action = strtolower(trim((string) ($step['action'] ?? $step['type'] ?? '')));
        $cible = trim((string) ($step['cible'] ?? ''));
        $selecteur = trim((string) ($step['selecteur'] ?? ''));
        $valeur = trim((string) ($step['valeur'] ?? ''));

        $mappedAction = match ($action) {
            'left_click', 'double_click', 'triple_click', 'right_click' => $action,
            'key' => 'press_key',
            default => $action,
        };

        $normalized = $step;
        if ($mappedAction !== '') {
            $normalized['action'] = $mappedAction;
        }
        if ($selecteur !== '' && (!isset($normalized['selector']) || trim((string) $normalized['selector']) === '')) {
            $normalized['selector'] = $selecteur;
        }
        if ($cible !== '') {
            if (!isset($normalized['label']) || trim((string) $normalized['label']) === '') {
                $normalized['label'] = $cible;
            }
            $hasSelector = isset($normalized['selector']) && trim((string) $normalized['selector']) !== '';
            $hasText = isset($normalized['text']) && trim((string) $normalized['text']) !== '';
            if (!$hasSelector && !$hasText) {
                $isCss = preg_match('/^[#.\[]/', $cible) === 1
                    || preg_match('/^[a-z][a-z0-9-]*(\[[^\]]+\]|#[A-Za-z0-9_-]+|\.[A-Za-z0-9_-]+)+$/i', $cible) === 1;
                if ($isCss) {
                    $normalized['selector'] = $cible;
                } else {
                    $normalized['text'] = $cible;
                }
            }
        }
        if ($valeur !== '') {
            if ($mappedAction === 'press_key') {
                if (!isset($normalized['key']) || trim((string) $normalized['key']) === '') {
                    $normalized['key'] = match (strtolower($valeur)) {
                        'return', 'enter', 'entrée', 'entree' => 'Enter',
                        'backspace' => 'Backspace',
                        'esc', 'escape', 'echap', 'échap' => 'Escape',
                        'tab' => 'Tab',
                        'space', 'espace' => 'Space',
                        default => $valeur,
                    };
                }
            } elseif (!isset($normalized['value']) || (string) $normalized['value'] === '') {
                $normalized['value'] = $valeur;
            }
        }

        return $normalized;
    }

    /**
     * Strips any sensitive keys and ensures supplier neutrality in returned `guide` JSON.
     *
     * @param array<mixed> $guide
     * @return array<string,mixed>
     */
    private static function sanitizeGuide(array $guide): array
    {
        unset($guide['cookies'], $guide['storage_state'], $guide['storageState'], $guide['origins']);
        if (is_string($guide['title'] ?? null)) {
            $guide['title'] = ProviderNames::hide($guide['title']);
        }

        $cleanSteps = [];
        if (is_array($guide['steps'] ?? null)) {
            foreach ($guide['steps'] as $step) {
                if (!is_array($step)) {
                    continue;
                }
                unset($step['cookies'], $step['storage_state'], $step['storageState']);
                if (is_string($step['label'] ?? null)) {
                    $step['label'] = ProviderNames::hide($step['label']);
                }
                $cleanSteps[] = $step;
            }
        }
        $guide['steps'] = $cleanSteps;

        return $guide;
    }
}

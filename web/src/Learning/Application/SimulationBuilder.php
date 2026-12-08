<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Infrastructure\MediaStore;
use DateTimeImmutable;
use DateTimeInterface;
use Shared\Domain\ProviderNames;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 13, PR 13.1: Builds canonical DemoBox Mirror N1 simulation manifests
 * from Windows workstation recordings (`MediaAssetEntity`) and Cloud Capture Web
 * guides (`demo-browser`), and regenerates them automatically on Lot 8 chapter replays.
 *
 * Security & RGPD invariants:
 * - Never persists raw base64 screenshots in DB: uploads before-action images under
 *   `media/{workspaceId}/...` so `PurgeWorkspaceStorage` & `MediaPrivacyEraser` purge them.
 * - Never persists sensitive `expected_input` (passwords, OTP, tokens, secrets).
 * - Applies `ProviderNames::hide()` to all user-visible instructions/hints.
 * - Strictly backward-compatible with legacy `guide.json` / `MediaAssetEntity::$steps`.
 */
final class SimulationBuilder
{
    private const DEFAULT_WIDTH = 1280;
    private const DEFAULT_HEIGHT = 720;
    private const LEGACY_NORM_W = 0.07;
    private const LEGACY_NORM_H = 0.06;
    private const SENSITIVE_PATTERN = '/(password|passwd|mot\s*de\s*passe|secret|token|jeton|api[_-]?key|cl[eé]\s*api|otp|2fa|code\s*pin|pin\s*code)/iu';

    public function __construct(
        private MediaStore $store,
    ) {
    }

    /**
     * Builds (or regenerates) the Mirror N1 manifest for a Windows `MediaAssetEntity`
     * and stores it directly on the entity (`simulation_manifest`).
     *
     * @return array<string,mixed>
     */
    public function buildForAsset(MediaAssetEntity $asset): array
    {
        $rawSteps = $asset->getSteps() ?? [];
        $scenarioSteps = $asset->getScenario()?->getScenario()['etapes']
            ?? $asset->getTrainingRequest()->getScenario()['etapes']
            ?? [];
        if (!is_array($scenarioSteps)) {
            $scenarioSteps = [];
        }

        $chapters = $asset->getChapters();
        $stepNumbers = [];
        foreach ($chapters as $ch) {
            if ($ch['step'] >= 1) {
                $stepNumbers[$ch['step']] = true;
            }
        }
        foreach (array_keys($rawSteps) as $key) {
            if (ctype_digit((string) $key) && (int) $key >= 1) {
                $stepNumbers[(int) $key] = true;
            }
        }
        if ($stepNumbers === [] && $scenarioSteps !== []) {
            for ($i = 1; $i <= count($scenarioSteps); $i++) {
                $stepNumbers[$i] = true;
            }
        }
        ksort($stepNumbers);

        $viewportW = self::DEFAULT_WIDTH;
        $viewportH = self::DEFAULT_HEIGHT;
        $builtSteps = [];
        $interactiveCount = 0;

        foreach (array_keys($stepNumbers) as $stepNumber) {
            $captured = is_array($rawSteps[(string) $stepNumber] ?? null) ? $rawSteps[(string) $stepNumber] : [];
            $scenario = is_array($scenarioSteps[$stepNumber - 1] ?? null) ? $scenarioSteps[$stepNumber - 1] : [];

            $vw = $viewportW;
            $vh = $viewportH;
            if (
                is_array($captured['viewport'] ?? null)
                && count($captured['viewport']) === 2
                && is_numeric($captured['viewport'][0] ?? null)
                && is_numeric($captured['viewport'][1] ?? null)
            ) {
                $vw = max(1, (int) $captured['viewport'][0]);
                $vh = max(1, (int) $captured['viewport'][1]);
                $viewportW = $vw;
                $viewportH = $vh;
            }

            $action = self::normalizeAction(
                is_string($captured['action'] ?? null)
                    ? $captured['action']
                    : (is_string($scenario['action'] ?? null) ? $scenario['action'] : 'click'),
            );
            $cible = is_string($scenario['cible'] ?? null) ? trim($scenario['cible']) : '';
            $attendu = is_string($scenario['attendu'] ?? null) ? trim($scenario['attendu']) : '';
            $instruction = ProviderNames::hide($cible !== '' ? $cible : "Étape {$stepNumber}");
            $hint = $attendu !== '' ? ProviderNames::hide($attendu) : null;

            $beforeFile = is_string($captured['before'] ?? null) ? trim($captured['before']) : '';
            if ($beforeFile === '') {
                $outputGuide = $asset->getOutput()['guide'] ?? null;
                if (is_array($outputGuide) && is_string($outputGuide[(string) $stepNumber] ?? null)) {
                    $beforeFile = trim($outputGuide[(string) $stepNumber]);
                }
            }
            $beforeImageKey = $beforeFile !== '' ? $asset->prefix() . 'hls/' . $beforeFile : null;

            [$hotspotRect, $normRect] = self::resolveRects($captured, $vw, $vh);

            $rawExpected = is_string($captured['expected_input'] ?? null)
                ? $captured['expected_input']
                : (in_array($action, ['type', 'key'], true) && is_string($scenario['valeur'] ?? null) ? $scenario['valeur'] : null);
            $expectedInput = self::sanitizeExpectedInput($rawExpected, $cible . ' ' . $attendu);

            $interactive = $normRect !== null || $expectedInput !== null;
            if ($interactive) {
                $interactiveCount++;
            }

            $builtSteps[] = [
                'step_index' => count($builtSteps),
                'step_number' => $stepNumber,
                'action' => $action,
                'instruction' => $instruction,
                'hint' => $hint,
                'before_image_key' => $beforeImageKey,
                'hotspot_rect' => $hotspotRect,
                'norm_rect' => $normRect,
                'expected_input' => $expectedInput,
                'interactive' => $interactive,
            ];
        }

        $manifest = [
            'version' => 1,
            'source' => 'workstation',
            'asset_id' => (string) $asset->getId(),
            'request_id' => (string) $asset->getTrainingRequest()->getId(),
            'viewport' => ['width' => $viewportW, 'height' => $viewportH],
            'step_count' => count($builtSteps),
            'interactive_count' => $interactiveCount,
            'generated_at' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'steps' => $builtSteps,
        ];

        $asset->storeSimulationManifest($manifest);

        return $manifest;
    }

    /**
     * Builds a canonical Mirror N1 manifest from a Cloud Capture Web `guide` payload.
     * Persists any `before_screenshot_base64` frames under `media/{workspaceId}/cloud-captures/{runId}/`
     * (automatically covered by RGPD/DPA storage purgers) so zero base64 is stored in DB.
     *
     * @param array<string,mixed> $guide
     * @return array<string,mixed>
     */
    public function buildFromCloudGuide(
        WorkspaceEntity $workspace,
        array $guide,
        string $runPrefix,
        ?TrainingRequestEntity $request = null,
    ): array {
        $viewport = is_array($guide['viewport'] ?? null) ? $guide['viewport'] : [];
        $vw = max(1, (int) ($viewport['width'] ?? self::DEFAULT_WIDTH));
        $vh = max(1, (int) ($viewport['height'] ?? self::DEFAULT_HEIGHT));
        $cleanPrefix = trim($runPrefix, '/');

        $rawSteps = is_array($guide['steps'] ?? null) ? $guide['steps'] : [];
        $builtSteps = [];
        $interactiveCount = 0;

        foreach ($rawSteps as $idx => $step) {
            if (!is_array($step)) {
                continue;
            }
            $stepNumber = $idx + 1;
            $action = self::normalizeAction(is_string($step['action'] ?? null) ? $step['action'] : 'click');
            $label = is_string($step['label'] ?? null) && trim($step['label']) !== ''
                ? trim($step['label'])
                : "Étape {$stepNumber}";
            $selector = is_string($step['selector'] ?? null) ? trim($step['selector']) : '';
            $instruction = ProviderNames::hide($label);

            $beforeImageKey = null;
            if (is_string($step['before_image_key'] ?? null) && trim($step['before_image_key']) !== '') {
                $beforeImageKey = trim($step['before_image_key']);
            } elseif (
                is_string($step['before_screenshot_base64'] ?? null)
                && $step['before_screenshot_base64'] !== ''
                && $this->store->isConfigured()
            ) {
                $decoded = base64_decode($step['before_screenshot_base64'], true);
                if (is_string($decoded) && $decoded !== '') {
                    $key = "{$cleanPrefix}/step_{$stepNumber}_before.jpg";
                    $this->store->put($key, $decoded, 'image/jpeg');
                    $beforeImageKey = $key;
                }
            }

            [$hotspotRect, $normRect] = self::resolveRects($step, $vw, $vh);

            $rawExpected = is_string($step['expected_input'] ?? null) ? $step['expected_input'] : null;
            $expectedInput = self::sanitizeExpectedInput($rawExpected, $label . ' ' . $selector);

            $interactive = $normRect !== null || $expectedInput !== null;
            if ($interactive) {
                $interactiveCount++;
            }

            $builtSteps[] = [
                'step_index' => count($builtSteps),
                'step_number' => $stepNumber,
                'action' => $action,
                'instruction' => $instruction,
                'hint' => $selector !== '' ? ProviderNames::hide($selector) : null,
                'before_image_key' => $beforeImageKey,
                'hotspot_rect' => $hotspotRect,
                'norm_rect' => $normRect,
                'expected_input' => $expectedInput,
                'expected_selector' => $selector !== '' ? $selector : null,
                'interactive' => $interactive,
            ];
        }

        return [
            'version' => 1,
            'source' => 'cloud',
            'workspace_id' => (string) $workspace->getId(),
            'request_id' => $request !== null ? (string) $request->getId() : null,
            'viewport' => ['width' => $vw, 'height' => $vh],
            'step_count' => count($builtSteps),
            'interactive_count' => $interactiveCount,
            'generated_at' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'steps' => $builtSteps,
        ];
    }

    /**
     * Resolves clamped pixel `hotspot_rect` and normalized `[0..1]` `norm_rect` from modern
     * `hotspot_rect` OR legacy `point: [fx, fy]` (full backward compatibility).
     *
     * @param array<string,mixed> $step
     * @return array{0:?array{x:int,y:int,w:int,h:int,cx:int,cy:int},1:?array{x:float,y:float,w:float,h:float,cx:float,cy:float}}
     */
    public static function resolveRects(array $step, int $vw, int $vh): array
    {
        $vw = max(1, $vw);
        $vh = max(1, $vh);
        $r4 = static fn(float $v): float => round(max(0.0, min(1.0, $v)), 4);

        if (is_array($step['hotspot_rect'] ?? null)) {
            $hr = $step['hotspot_rect'];
            $w = min($vw, max(1, (int) round((float) ($hr['w'] ?? 1))));
            $h = min($vh, max(1, (int) round((float) ($hr['h'] ?? 1))));
            $x = max(0, min($vw - $w, (int) round((float) ($hr['x'] ?? 0))));
            $y = max(0, min($vh - $h, (int) round((float) ($hr['y'] ?? 0))));
            $cx = max($x, min($x + $w, (int) round((float) ($hr['cx'] ?? ($x + $w / 2)))));
            $cy = max($y, min($y + $h, (int) round((float) ($hr['cy'] ?? ($y + $h / 2)))));

            $hotspot = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'cx' => $cx, 'cy' => $cy];
            $norm = [
                'x' => $r4($x / $vw),
                'y' => $r4($y / $vh),
                'w' => $r4($w / $vw),
                'h' => $r4($h / $vh),
                'cx' => $r4($cx / $vw),
                'cy' => $r4($cy / $vh),
            ];

            return [$hotspot, $norm];
        }

        // Legacy fallback: Windows guides prior to Lot 13 only recorded `point: [fx, fy]`.
        $point = $step['point'] ?? null;
        if (is_array($point) && count($point) === 2 && is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null)) {
            $ncx = max(0.0, min(1.0, (float) $point[0]));
            $ncy = max(0.0, min(1.0, (float) $point[1]));
            $nw = self::LEGACY_NORM_W;
            $nh = self::LEGACY_NORM_H;
            $nx = max(0.0, min(1.0 - $nw, $ncx - $nw / 2));
            $ny = max(0.0, min(1.0 - $nh, $ncy - $nh / 2));

            $w = max(1, min($vw, (int) round($nw * $vw)));
            $h = max(1, min($vh, (int) round($nh * $vh)));
            $x = max(0, min($vw - $w, (int) round($nx * $vw)));
            $y = max(0, min($vh - $h, (int) round($ny * $vh)));
            $cx = max($x, min($x + $w, (int) round($ncx * $vw)));
            $cy = max($y, min($y + $h, (int) round($ncy * $vh)));

            return [
                ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'cx' => $cx, 'cy' => $cy],
                [
                    'x' => $r4($nx),
                    'y' => $r4($ny),
                    'w' => $r4($nw),
                    'h' => $r4($nh),
                    'cx' => $r4($ncx),
                    'cy' => $r4($ncy),
                ],
            ];
        }

        return [null, null];
    }

    public static function isSensitiveContext(string $context): bool
    {
        return preg_match(self::SENSITIVE_PATTERN, $context) === 1;
    }

    public static function sanitizeExpectedInput(?string $value, string $context = ''): ?string
    {
        if ($value === null || trim($value) === '' || self::isSensitiveContext($context)) {
            return null;
        }

        return mb_substr(trim($value), 0, 500);
    }

    private static function normalizeAction(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'left_click', 'double_click', 'triple_click', 'right_click', 'left_click_drag', 'click' => 'click',
            'type', 'fill' => 'type',
            'key', 'press_key' => 'key',
            'select' => 'select',
            'hover' => 'hover',
            'scroll' => 'scroll',
            'navigate' => 'navigate',
            'wait' => 'wait',
            default => 'click',
        };
    }
}

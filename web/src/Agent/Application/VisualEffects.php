<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use InvalidArgumentException;

/**
 * Declarative server-side visual effects applied over filmed tutorials natively by
 * `media-worker` via OpenScreen (`openscreen-render` annotations, WGSL shaders, and zooms),
 * strictly bounded inside filmed chapters so annotations never bleed onto intro/outro cartons.
 *
 * Supported kinds:
 *  - `arrow`: crisp OpenScreen vector arrow (`figure`) from `[x1,y1]` to `[x2,y2]` (+ optional badge)
 *  - `callout`: animated OpenScreen text badge (`pop`) anchored at `[x,y]`
 *  - `spotlight`: WGSL dimmed backdrop with luminous rounded cutout around `[x,y,w,h]`
 *  - `ripple`: WGSL expanding concentric click ring at `[x,y]`
 *  - `zoom`: smooth OpenScreen spring camera zoom (`1.1x..2.4x`) focused on `[x,y]`
 *  - `blur`: localized OpenScreen Kawase blur/mosaic over `[x,y,w,h]`
 *  - `keystroke`: animated IBM Plex Mono shortcut pill (e.g. `["Ctrl", "S"]`)
 *  - `motion_insert`: animated top banner card (`rise`) for vigilance / key takeaways
 */
final class VisualEffects
{
    public const MAX_EFFECTS = 30;
    public const KINDS = ['arrow', 'callout', 'spotlight', 'ripple', 'zoom', 'blur', 'keystroke', 'motion_insert'];
    public const ANCHORS = ['top', 'bottom', 'left', 'right'];
    public const KEY_POSITIONS = ['bottom-center', 'bottom-right', 'top-right'];
    public const BLUR_STYLES = ['blur', 'mosaic'];

    /**
     * Validates and normalizes untrusted model/user input into clean declarative effect items.
     *
     * @param mixed $raw
     * @param list<int> $validSteps
     * @return list<array<string,mixed>>
     */
    public static function read(mixed $raw, array $validSteps = []): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentException('visual_effects doit être une liste d\'effets.');
        }
        if (count($raw) > self::MAX_EFFECTS) {
            throw new InvalidArgumentException('Au plus ' . self::MAX_EFFECTS . ' effets visuels par vidéo.');
        }

        $clean = [];
        foreach ($raw as $idx => $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException("L'effet #" . ($idx + 1) . ' doit être un objet.');
            }
            $kind = is_string($item['kind'] ?? null) ? strtolower(trim($item['kind'])) : '';
            if (!in_array($kind, self::KINDS, true)) {
                throw new InvalidArgumentException("Type d'effet inconnu : « {$kind} ». Types autorisés : " . implode(', ', self::KINDS) . '.');
            }

            $out = ['kind' => $kind];

            // Optional step binding (recommended for recorded tutorials so timing tracks mounted chapters).
            if (isset($item['step']) && $item['step'] !== null) {
                if (!is_int($item['step']) || ($validSteps !== [] && !in_array($item['step'], $validSteps, true))) {
                    throw new InvalidArgumentException("L'effet {$kind} vise une étape inexistante.");
                }
                $out['step'] = $item['step'];
            }

            // Optional explicit or step-relative timing in milliseconds.
            foreach (['start_ms', 'end_ms', 'at_ms', 'offset_ms', 'duration_ms'] as $tKey) {
                if (isset($item[$tKey]) && is_numeric($item[$tKey])) {
                    $val = (int) round((float) $item[$tKey]);
                    if ($val < 0 || $val > 3_600_000) {
                        throw new InvalidArgumentException("Horodatage {$tKey} invalide sur l'effet {$kind}.");
                    }
                    $out[$tKey] = $val;
                }
            }
            if (isset($out['start_ms'], $out['end_ms']) && $out['end_ms'] <= $out['start_ms']) {
                throw new InvalidArgumentException("end_ms doit être strictement supérieur à start_ms sur l'effet {$kind}.");
            }

            if (isset($item['color']) && is_string($item['color']) && preg_match('/\A#[0-9a-fA-F]{6}\z/', trim($item['color'])) === 1) {
                $out['color'] = strtoupper(trim($item['color']));
            }

            switch ($kind) {
                case 'arrow':
                    $out['from'] = self::readPoint($item['from'] ?? null, 'arrow.from');
                    $out['to'] = self::readPoint($item['to'] ?? null, 'arrow.to');
                    $out['curved'] = (bool) ($item['curved'] ?? true);
                    if (is_string($item['label'] ?? null) && trim($item['label']) !== '') {
                        $out['label'] = mb_substr(trim($item['label']), 0, 80);
                    }
                    break;

                case 'callout':
                    $out['x'] = self::readUnit($item['x'] ?? ($item['point'][0] ?? null), 'callout.x');
                    $out['y'] = self::readUnit($item['y'] ?? ($item['point'][1] ?? null), 'callout.y');
                    $title = is_string($item['title'] ?? null) ? trim($item['title']) : '';
                    if ($title === '') {
                        throw new InvalidArgumentException('Un callout requiert un titre court.');
                    }
                    $out['title'] = mb_substr($title, 0, 90);
                    if (is_string($item['body'] ?? null) && trim($item['body']) !== '') {
                        $out['body'] = mb_substr(trim($item['body']), 0, 180);
                    }
                    if (is_string($item['badge'] ?? null) && trim($item['badge']) !== '') {
                        $out['badge'] = mb_substr(trim($item['badge']), 0, 24);
                    }
                    $anchor = is_string($item['anchor'] ?? null) ? strtolower(trim($item['anchor'])) : 'top';
                    $out['anchor'] = in_array($anchor, self::ANCHORS, true) ? $anchor : 'top';
                    break;

                case 'spotlight':
                    $out['box'] = self::readBox($item['box'] ?? null, 'spotlight.box');
                    $dim = isset($item['dim']) && is_numeric($item['dim']) ? (float) $item['dim'] : 0.48;
                    $out['dim'] = round(max(0.15, min(0.78, $dim)), 2);
                    $out['radius'] = isset($item['radius']) && is_numeric($item['radius'])
                        ? max(0, min(48, (int) round((float) $item['radius'])))
                        : 14;
                    if (is_string($item['label'] ?? null) && trim($item['label']) !== '') {
                        $out['label'] = mb_substr(trim($item['label']), 0, 80);
                    }
                    break;

                case 'ripple':
                    $out['x'] = self::readUnit($item['x'] ?? ($item['point'][0] ?? null), 'ripple.x');
                    $out['y'] = self::readUnit($item['y'] ?? ($item['point'][1] ?? null), 'ripple.y');
                    $out['rings'] = isset($item['rings']) && is_numeric($item['rings'])
                        ? max(1, min(3, (int) $item['rings']))
                        : 2;
                    break;

                case 'zoom':
                    $out['x'] = self::readUnit($item['x'] ?? ($item['point'][0] ?? null), 'zoom.x');
                    $out['y'] = self::readUnit($item['y'] ?? ($item['point'][1] ?? null), 'zoom.y');
                    $scale = isset($item['scale']) && is_numeric($item['scale']) ? (float) $item['scale'] : 1.45;
                    $out['scale'] = round(max(1.1, min(2.4, $scale)), 2);
                    break;

                case 'blur':
                    $out['box'] = self::readBox($item['box'] ?? null, 'blur.box');
                    $style = is_string($item['style'] ?? null) ? strtolower(trim($item['style'])) : 'blur';
                    $out['style'] = in_array($style, self::BLUR_STYLES, true) ? $style : 'blur';
                    break;

                case 'keystroke':
                    $keys = is_array($item['keys'] ?? null) ? array_values(array_filter(array_map(
                        static fn($k): string => is_string($k) ? mb_substr(trim($k), 0, 18) : '',
                        $item['keys'],
                    ), static fn(string $k): bool => $k !== '')) : [];
                    if ($keys === [] || count($keys) > 4) {
                        throw new InvalidArgumentException('keystroke requiert 1 à 4 touches (ex. ["Ctrl", "S"]).');
                    }
                    $out['keys'] = $keys;
                    $pos = is_string($item['position'] ?? null) ? strtolower(trim($item['position'])) : 'bottom-right';
                    $out['position'] = in_array($pos, self::KEY_POSITIONS, true) ? $pos : 'bottom-right';
                    break;

                case 'motion_insert':
                    $headline = is_string($item['headline'] ?? null) ? trim($item['headline']) : '';
                    if ($headline === '') {
                        throw new InvalidArgumentException('motion_insert requiert un titre court (headline).');
                    }
                    $out['headline'] = mb_substr($headline, 0, 90);
                    if (is_string($item['subtitle'] ?? null) && trim($item['subtitle']) !== '') {
                        $out['subtitle'] = mb_substr(trim($item['subtitle']), 0, 160);
                    }
                    if (is_string($item['badge'] ?? null) && trim($item['badge']) !== '') {
                        $out['badge'] = mb_substr(trim($item['badge']), 0, 32);
                    }
                    break;
            }

            $clean[] = $out;
        }

        return $clean;
    }

    /**
     * Reads stored visual effects & options from a `MediaAssetEntity`'s narration edits.
     *
     * @return array{effects: list<array<string,mixed>>, auto_click_ripples: bool, sfx_enabled: bool}
     */
    public static function of(MediaAssetEntity $asset): array
    {
        $edits = is_array($asset->getNarration()['edits'] ?? null) ? $asset->getNarration()['edits'] : [];

        return [
            'effects' => is_array($edits['visual_effects'] ?? null) ? array_values($edits['visual_effects']) : [],
            'auto_click_ripples' => (bool) ($edits['auto_click_ripples'] ?? false),
            'sfx_enabled' => (bool) ($edits['sfx_enabled'] ?? false),
        ];
    }

    /**
     * Builds the concrete worker payload (expanding auto-click ripples from `steps` + `chapters`
     * when enabled, and attaching chapter metadata so `media-worker` maps step-bound effects onto
     * the exact post-montage timeline).
     *
     * @param list<array<string,mixed>> $chapters
     * @return array<string,mixed>|null
     */
    public static function forWorker(MediaAssetEntity $asset, array $chapters): ?array
    {
        $cfg = self::of($asset);
        $effects = $cfg['effects'];
        $stepsMeta = is_array($asset->getSteps()) ? $asset->getSteps() : [];

        if ($cfg['auto_click_ripples']) {
            foreach ($chapters as $ch) {
                $stepNo = (int) ($ch['step'] ?? 0);
                $stepInfo = $stepsMeta[(string) $stepNo] ?? null;
                $point = is_array($stepInfo['point'] ?? null) ? $stepInfo['point'] : null;
                if ($point !== null && count($point) === 2) {
                    $clickOffset = isset($ch['click_ms'], $ch['start_ms'])
                        ? max(0, (int) $ch['click_ms'] - (int) $ch['start_ms'])
                        : 300;
                    $effects[] = [
                        'kind' => 'ripple',
                        'step' => $stepNo,
                        'offset_ms' => $clickOffset,
                        'duration_ms' => 850,
                        'x' => (float) $point[0],
                        'y' => (float) $point[1],
                        'rings' => 2,
                        '_auto' => true,
                    ];
                }
            }
        }

        if ($effects === [] && !$cfg['sfx_enabled']) {
            return null;
        }

        return [
            'effects' => $effects,
            'sfx_enabled' => $cfg['sfx_enabled'],
        ];
    }

    /** @return array{0:float,1:float} */
    private static function readPoint(mixed $raw, string $field): array
    {
        if (!is_array($raw) || count($raw) !== 2) {
            throw new InvalidArgumentException("{$field} doit être un couple [x, y] entre 0 et 1.");
        }

        return [
            self::readUnit($raw[0] ?? null, "{$field}[0]"),
            self::readUnit($raw[1] ?? null, "{$field}[1]"),
        ];
    }

    /** @return array{0:float,1:float,2:float,3:float} */
    private static function readBox(mixed $raw, string $field): array
    {
        if (!is_array($raw) || count($raw) !== 4) {
            throw new InvalidArgumentException("{$field} doit être un rectangle [x, y, w, h] entre 0 et 1.");
        }
        $x = self::readUnit($raw[0] ?? null, "{$field}[0]");
        $y = self::readUnit($raw[1] ?? null, "{$field}[1]");
        $w = self::readUnit($raw[2] ?? null, "{$field}[2]");
        $h = self::readUnit($raw[3] ?? null, "{$field}[3]");
        if ($w < 0.01 || $h < 0.01) {
            throw new InvalidArgumentException("{$field} doit avoir une largeur et hauteur >= 0.01.");
        }

        return [$x, $y, min(1.0 - $x, $w), min(1.0 - $y, $h)];
    }

    private static function readUnit(mixed $raw, string $field): float
    {
        if (!is_numeric($raw)) {
            throw new InvalidArgumentException("{$field} doit être un nombre entre 0 et 1.");
        }
        $v = (float) $raw;
        if ($v < 0.0 || $v > 1.0) {
            throw new InvalidArgumentException("{$field} doit être compris entre 0 et 1.");
        }

        return round($v, 4);
    }
}

<?php

declare(strict_types=1);

namespace Agent\Application;

use InvalidArgumentException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The style of a company's guides (decided on 10/11: one per company, set in
 * the back office): the background behind each capture, its corners, its
 * shadow, and the accent of the texts. By default, the colours of its logo.
 */
final class GuideTheme
{
    /** The gradients we draw ourselves, from two colours each. */
    public const GRADIENTS = [
        'foret' => ['#1d4b3e', '#3e9a78'],
        'ocean' => ['#0f3b5f', '#2f8fbf'],
        'aurore' => ['#5b2a86', '#e0607e'],
        'sable' => ['#c99a5b', '#f2dcb3'],
        'ardoise' => ['#2b2f36', '#5a6170'],
        'lavande' => ['#6d5bd0', '#b9a7f2'],
        'corail' => ['#d9534f', '#f6a26b'],
        'nuit' => ['#0b1020', '#283a6b'],
    ];
    public const CORNERS = ['sharp' => 0, 'curved' => 14, 'round' => 28];
    public const SHADOWS = ['none', 'soft', 'strong'];
    private const DEFAULT = ['background' => 'auto', 'color' => '#1d4b3e', 'corners' => 'curved', 'shadow' => 'soft', 'accent' => null];

    /**
     * What the company chose, completed by the defaults.
     *
     * @return array{background:string,color:string,corners:string,shadow:string,accent:?string}
     */
    public static function of(WorkspaceEntity $workspace): array
    {
        $saved = $workspace->getGuideTheme() ?? [];

        return array_intersect_key($saved, self::DEFAULT) + self::DEFAULT;
    }

    /**
     * A theme sent by the back office, checked: only what is known, colours as #rrggbb.
     *
     * @param mixed $input untrusted
     * @return array{background:string,color:string,corners:string,shadow:string,accent:?string}
     */
    public static function valid(mixed $input): array
    {
        if (!is_array($input)) {
            throw new InvalidArgumentException('A theme is an object.');
        }
        $background = (string) ($input['background'] ?? 'auto');
        $color = strtolower((string) ($input['color'] ?? self::DEFAULT['color']));
        $accent = isset($input['accent']) && $input['accent'] !== null ? strtolower((string) $input['accent']) : null;
        $hex = static fn(string $c): bool => preg_match('/\A#[0-9a-f]{6}\z/', $c) === 1;
        if (!in_array($background, ['auto', 'solid', ...array_keys(self::GRADIENTS)], true)) {
            throw new InvalidArgumentException('Unknown background.');
        }
        if (!$hex($color) || ($accent !== null && !$hex($accent))) {
            throw new InvalidArgumentException('A colour is written #rrggbb.');
        }
        $corners = (string) ($input['corners'] ?? 'curved');
        $shadow = (string) ($input['shadow'] ?? 'soft');
        if (!array_key_exists($corners, self::CORNERS) || !in_array($shadow, self::SHADOWS, true)) {
            throw new InvalidArgumentException('Unknown corners or shadow.');
        }

        return ['background' => $background, 'color' => $color, 'corners' => $corners, 'shadow' => $shadow, 'accent' => $accent];
    }

    /**
     * The theme as the pages draw it: the CSS of the background, the radius, the shadow and the accent.
     *
     * @param array{background:string,color:string,corners:string,shadow:string,accent:?string} $theme
     * @param ?array{0:string,1:string} $logo The colours of the logo, for « auto ».
     * @return array{background:string,radius:int,shadow:string,accent:string}
     */
    public static function css(array $theme, ?array $logo): array
    {
        [$a, $b] = match (true) {
            $theme['background'] === 'auto' => $logo ?? self::GRADIENTS['foret'],
            $theme['background'] === 'solid' => [$theme['color'], $theme['color']],
            default => self::GRADIENTS[$theme['background']],
        };

        return [
            'background' => "radial-gradient(120% 120% at 0% 0%, {$b} 0%, {$a} 55%, " . self::darker($a) . ' 100%)',
            'radius' => self::CORNERS[$theme['corners']],
            'shadow' => match ($theme['shadow']) {
                'none' => 'none',
                'strong' => '0 40px 80px -20px rgba(0,0,0,.55), 0 12px 24px -8px rgba(0,0,0,.35)',
                default => '0 30px 60px -24px rgba(0,0,0,.40), 0 8px 18px -6px rgba(0,0,0,.20)',
            },
            'accent' => $theme['accent'] ?? ($logo[0] ?? '#1d4b3e'),
        ];
    }

    /** A colour a third darker, for the far side of the gradient. */
    public static function darker(string $hex): string
    {
        $rgb = sscanf($hex, '#%02x%02x%02x') ?? [0, 0, 0];

        return sprintf('#%02x%02x%02x', ...array_map(static fn(mixed $c): int => (int) round((int) $c * 0.66), $rgb));
    }
}

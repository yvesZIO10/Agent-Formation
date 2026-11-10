<?php

declare(strict_types=1);

namespace Agent\Application;

/**
 * How each capture of the guide is laid out (decided on 10/11: chosen here,
 * changed by the creator in the canvas if he wishes):
 * - `full`: the capture alone, large;
 * - `zoom`: the whole screen small, and a magnifier on the point clicked;
 * - `before_after`: the screen before and after, side by side, when it changes a lot;
 * - `sequence`: short steps that follow one another (a typing, then a key), side by side.
 */
final class GuideLayouts
{
    public const KINDS = ['full', 'zoom', 'before_after', 'sequence'];
    /** Above this share of the screen changed, a step is shown before and after. */
    public const BIG_CHANGE = 0.35;
    /** At most this many steps in one sequence. */
    public const SEQUENCE_MAX = 3;

    /**
     * The layout of each step, by its number. `$steps` are the gestures of the scenario (`action`), `$captured` what
     * the workstation sent per step: its point (fractions) and how much the screen changed.
     *
     * @param list<array<string,mixed>> $steps the `etapes` of the scenario, in order
     * @param array<string,array{point?:?array{0:float,1:float},change?:?float,before?:?string,after?:?string}> $captured by step number
     * @param array<string,string> $chosen what the creator forced, by step number
     * @return array<string,array{kind:string,group?:list<int>,in?:int}>
     */
    public static function choose(array $steps, array $captured, array $chosen = []): array
    {
        $layouts = [];
        $short = static fn(array $s): bool => in_array($s['action'] ?? '', ['type', 'key'], true);
        $n = count($steps);
        for ($i = 0; $i < $n; $i++) {
            $number = $i + 1;
            $c = $captured[(string) $number] ?? [];
            $kind = match (true) {
                isset($chosen[(string) $number]) && in_array($chosen[(string) $number], self::KINDS, true) => $chosen[(string) $number],
                $short($steps[$i]) && $i + 1 < $n && $short($steps[$i + 1]) => 'sequence',
                ($c['change'] ?? 0.0) > self::BIG_CHANGE && isset($c['before'], $c['after']) => 'before_after',
                isset($c['point']) && !$short($steps[$i]) => 'zoom',
                default => 'full',
            };
            if ($kind === 'zoom' && !isset($c['point'])) {
                $kind = 'full'; // A magnifier needs the point.
            }
            if ($kind === 'before_after' && !isset($c['before'], $c['after'])) {
                $kind = 'full';
            }
            $layouts[(string) $number] = ['kind' => $kind];
        }

        // The steps of a sequence go together, under the first: the next ones are not shown alone.
        for ($i = 1; $i <= $n; $i++) {
            if ($layouts[(string) $i]['kind'] !== 'sequence' || isset($layouts[(string) $i]['in'])) {
                continue;
            }
            $group = [$i];
            for ($j = $i + 1; $j <= $n && count($group) < self::SEQUENCE_MAX; $j++) {
                $forced = isset($chosen[(string) $j]) && $chosen[(string) $j] !== 'sequence';
                if ($forced || !$short($steps[$j - 1])) {
                    break;
                }
                $group[] = $j;
            }
            if (count($group) === 1) {
                $layouts[(string) $i] = ['kind' => 'full'];
                continue;
            }
            $layouts[(string) $i] = ['kind' => 'sequence', 'group' => $group];
            foreach (array_slice($group, 1) as $j) {
                $layouts[(string) $j] = ['kind' => 'sequence', 'in' => $i];
            }
        }

        return $layouts;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Application\GuideLayouts;
use Agent\Application\GuideTheme;
use PHPUnit\Framework\TestCase;

/** The layout of each capture of the guide, chosen by the platform, changed by the creator (decided on 10/11). */
final class GuideLayoutsTest extends TestCase
{
    public function testEachStepGetsTheLayoutThatShowsItBest(): void
    {
        $steps = [
            ['action' => 'left_click'],      // 1: a click with its point: a magnifier
            ['action' => 'left_click'],      // 2: a dialog opens: before and after
            ['action' => 'type'],            // 3 and 4: a typing then a key, together
            ['action' => 'key'],
            ['action' => 'left_click'],      // 5: a click without its point: the capture alone
        ];
        $captured = [
            '1' => ['point' => [0.5, 0.2], 'change' => 0.05, 'before' => 'a.jpg', 'after' => 'b.jpg'],
            '2' => ['point' => [0.3, 0.6], 'change' => 0.6, 'before' => 'c.jpg', 'after' => 'd.jpg'],
        ];
        $layouts = GuideLayouts::choose($steps, $captured);

        self::assertSame(['kind' => 'zoom'], $layouts['1']);
        self::assertSame(['kind' => 'before_after'], $layouts['2']);
        self::assertSame(['kind' => 'sequence', 'group' => [3, 4]], $layouts['3']);
        self::assertSame(['kind' => 'sequence', 'in' => 3], $layouts['4']);
        self::assertSame(['kind' => 'full'], $layouts['5']);
    }

    public function testTheCreatorDecidesButAMagnifierNeedsItsPoint(): void
    {
        $steps = [['action' => 'left_click'], ['action' => 'left_click'], ['action' => 'type']];
        $captured = ['1' => ['point' => [0.5, 0.2]]];
        $layouts = GuideLayouts::choose($steps, $captured, ['1' => 'full', '2' => 'zoom', '3' => 'sequence']);

        self::assertSame('full', $layouts['1']['kind'], 'what the creator chose wins');
        self::assertSame('full', $layouts['2']['kind'], 'no point, no magnifier');
        self::assertSame('full', $layouts['3']['kind'], 'a sequence of one step is a capture alone');
    }

    public function testASequenceStopsAtThreeAndAtAClick(): void
    {
        $steps = array_merge(array_fill(0, 4, ['action' => 'type']), [['action' => 'left_click']]);
        $layouts = GuideLayouts::choose($steps, []);

        self::assertSame([1, 2, 3], $layouts['1']['group'] ?? null);
        self::assertSame('full', $layouts['4']['kind'], 'the fourth typing, before a click, stands alone');
    }

    public function testTheStyleOfTheCompanyIsCheckedAndDrawn(): void
    {
        $theme = GuideTheme::valid(['background' => 'ocean', 'color' => '#1D4B3E', 'corners' => 'round', 'shadow' => 'strong']);
        self::assertSame(['background' => 'ocean', 'color' => '#1d4b3e', 'corners' => 'round', 'shadow' => 'strong', 'accent' => null], $theme);
        $css = GuideTheme::css($theme, ['#cc0000', '#ff8888']);
        self::assertStringContainsString('#2f8fbf', $css['background']);
        self::assertSame(28, $css['radius']);
        self::assertSame('#cc0000', $css['accent'], 'the accent of the logo by default');
        self::assertStringContainsString('#ff8888', GuideTheme::css(['background' => 'auto'] + $theme, ['#cc0000', '#ff8888'])['background']);

        foreach ([['background' => 'paillettes'], ['color' => 'red'], ['corners' => 'pointus'], ['accent' => '#12345']] as $wrong) {
            try {
                GuideTheme::valid($wrong);
                self::fail(json_encode($wrong) ?: '');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}

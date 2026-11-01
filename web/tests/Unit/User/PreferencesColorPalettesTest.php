<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use User\Domain\ValueObjects\Preferences;

final class PreferencesColorPalettesTest extends TestCase
{
    public function testKeepsWellFormedPalettesAndDropsTheRest(): void
    {
        $prefs = new Preferences(['color_palettes' => [
            ['id' => 'dakar-dusk', 'name' => '  Dakar  ', 'colors' => ['#f4f2f0', 'red', '#12AB9', '#776C50']],
            ['id' => 'dakar-dusk', 'name' => 'Doublon', 'colors' => ['#000000']],
            ['id' => 'NOT OK', 'name' => 'Id invalide', 'colors' => ['#000000']],
            ['id' => 'empty', 'name' => 'Sans couleur', 'colors' => ['nope']],
            ['id' => 'unnamed', 'colors' => ['#010203']],
        ]]);

        self::assertSame([
            ['id' => 'dakar-dusk', 'name' => 'Dakar', 'colors' => ['#F4F2F0', '#776C50']],
            ['id' => 'unnamed', 'name' => 'Palette', 'colors' => ['#010203']],
        ], $prefs->colorPalettes);
    }

    public function testAcceptsPalettesAsTheApiDecodesThem(): void
    {
        // UpdateAccountRequestHandler reçoit un corps JSON décodé en objets.
        $payload = json_decode('{"preferences":{"color_palettes":[{"id":"probe","name":"Probe","colors":["#123456"]}]}}');

        $prefs = new Preferences((array) $payload->preferences);

        self::assertSame([['id' => 'probe', 'name' => 'Probe', 'colors' => ['#123456']]], $prefs->colorPalettes);
    }

    public function testCapsPalettesAndColours(): void
    {
        $palettes = [];
        for ($i = 0; $i < Preferences::MAX_COLOR_PALETTES + 5; $i++) {
            $palettes[] = ['id' => "p$i", 'name' => "P$i", 'colors' => array_fill(0, 20, '#ABCDEF')];
        }

        $prefs = new Preferences(['color_palettes' => $palettes]);

        self::assertCount(Preferences::MAX_COLOR_PALETTES, $prefs->colorPalettes);
        self::assertCount(Preferences::MAX_PALETTE_COLORS, $prefs->colorPalettes[0]['colors']);
    }

    public function testAPartialUpdateLeavesPalettesAlone(): void
    {
        $stored = new Preferences(['color_palettes' => [['id' => 'a', 'name' => 'A', 'colors' => ['#000000']]]]);

        $merged = $stored->mergeWith(new Preferences(['disabled_tools' => ['web_search']]));

        self::assertSame($stored->colorPalettes, $merged->colorPalettes);
        self::assertSame(['web_search'], $merged->disabledTools);
    }

    public function testSavingPalettesReplacesTheList(): void
    {
        $stored = new Preferences(['color_palettes' => [['id' => 'a', 'name' => 'A', 'colors' => ['#000000']]]]);

        $merged = $stored->mergeWith(new Preferences(['color_palettes' => []]));

        self::assertSame([], $merged->colorPalettes);
    }
}

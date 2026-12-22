<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Application\GuidePages;
use PHPUnit\Framework\TestCase;

final class ShortGuideTest extends TestCase
{
    public function testTheShortClipIncludesTheKeyMomentWithoutEnteringAnotherChapter(): void
    {
        $range = static fn(int $key): array => GuidePages::clipWindow(['start_ms' => 10000, 'end_ms' => 20000, 'click_ms' => $key]);
        self::assertSame([10000, 16000], $range(11000));
        self::assertSame([13000, 19000], $range(17000));
        self::assertSame([14000, 20000], $range(19900));
        self::assertSame([3100, 4900], GuidePages::clipWindow(['start_ms' => 3100, 'end_ms' => 4900, 'click_ms' => 3600]));
        self::assertSame([0, 14000], GuidePages::clipWindow(['start_ms' => 0, 'end_ms' => 14000]));
    }

    private function example(): array
    {
        return [
            'title' => 'Correspondance à Rivage', 'logo' => null, 'company' => 'Quai & Ligne', 'date' => '20/12/2026',
            'theme' => ['background' => 'var(--ds-surface-1)', 'radius' => 12, 'shadow' => 'none', 'accent' => 'var(--ds-brand)'], 'introduction' => '', 'conclusion' => '',
            'reminder' => ['seconds' => 10, 'notes' => [
                1 => ['warning' => 'Descendez avant Jardin.', 'check' => 'Les repères.'],
                2 => ['warning' => '', 'check' => 'Tenez la porte.'],
            ]],
            'steps' => [
                1 => ['number' => 1, 'title' => 'Changer de ligne', 'comment' => 'Prenez la ligne bleue.',
                    'layout' => ['kind' => 'full'], 'image' => null, 'before' => null, 'after' => null, 'point' => null],
            ],
        ];
    }

    public function testOneActionRemovesCoverAndContentsWithoutLosingKeyInformation(): void
    {
        foreach (['guide', 'slides'] as $layout) {
            $doc = $this->example();
            $html = GuidePages::template($layout, ['doc' => $doc]);
            self::assertStringContainsString('Aide-mémoire · 10 s', $html);
            self::assertStringContainsString('Quai &amp; Ligne', $html);
            self::assertSame(1, substr_count($html, 'Prenez la ligne bleue.'));
            self::assertSame(1, substr_count($html, 'Descendez avant Jardin.'));
            self::assertSame(1, substr_count($html, '<section class='));
            self::assertStringNotContainsString('Sommaire', $html);
            unset($doc['reminder']);
            self::assertStringNotContainsString('Aide-mémoire', GuidePages::template($layout, ['doc' => $doc]));
        }
    }

    public function testFrenchTitlesAndTimesWrapAsWordsInShortLayouts(): void
    {
        $doc = $this->example();
        $doc['title'] = 'Atelier de gravure : à quelle heure venir selon votre niveau ?';
        $doc['steps'][1]['comment'] = '« Débutants » à 9 h & « Avancés » à 15 h !';
        foreach (['guide', 'slides'] as $layout) {
            $html = GuidePages::template($layout, ['doc' => $doc]);
            self::assertStringContainsString("<h1>Atelier de gravure\u{00A0}: à quelle heure venir selon votre niveau\u{00A0}?</h1>", $html);
            self::assertStringContainsString("«\u{00A0}Débutants\u{00A0}» à 9\u{00A0}h &amp; «\u{00A0}Avancés\u{00A0}» à 15\u{00A0}h\u{00A0}!", $html);
            self::assertStringContainsString('text-wrap: balance', $html);
        }
    }

    public function testAWarningAlreadyPrintedAsASentenceLeavesRoomForAUsefulCheck(): void
    {
        $doc = $this->example();
        $doc['steps'][1]['comment'] = 'Prenez la ligne bleue. Descendez avant Jardin !';
        foreach (['guide', 'slides'] as $layout) {
            $html = GuidePages::template($layout, ['doc' => $doc]);
            self::assertSame(1, substr_count($html, 'Descendez avant Jardin'));
            self::assertStringContainsString('Repère à vérifier</strong>Les repères.', $html);
            self::assertStringNotContainsString('Point de vigilance</strong>', $html);
        }
        $doc['steps'][1]['comment'] = 'Ne descendez pas avant Jardin.';
        self::assertStringContainsString('Point de vigilance</strong>Descendez avant Jardin.', GuidePages::template('guide', ['doc' => $doc]));
        $doc['steps'][1]['comment'] = 'Si le feu est vert, descendez avant Jardin.';
        self::assertStringContainsString('Point de vigilance</strong>Descendez avant Jardin.', GuidePages::template('slides', ['doc' => $doc]));
    }

    public function testTwoActionsProduceTwoSlidesAndOneSheet(): void
    {
        $doc = $this->example();
        $doc['steps'][2] = ['number' => 2, 'title' => 'Descendre', 'comment' => 'Tenez la porte.'] + $doc['steps'][1];
        foreach (['guide' => 1, 'slides' => 2] as $layout => $count) {
            $html = GuidePages::template($layout, ['doc' => $doc]);
            self::assertSame($count, substr_count($html, '<section class='));
            self::assertSame(1, substr_count($html, 'Tenez la porte.'));
            self::assertStringContainsString('Changer de ligne', $html);
            self::assertStringContainsString('Descendre', $html);
            self::assertStringContainsString('Descendez avant Jardin.', $html);
        }
    }
}

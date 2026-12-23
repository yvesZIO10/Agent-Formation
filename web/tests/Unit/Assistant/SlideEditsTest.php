<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Assistant\Application\SlideDeck;
use Assistant\Application\SlideEdits;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The slides moved, added, dressed by the assistant: a text and its design always go together. */
final class SlideEditsTest extends TestCase
{
    private const TEXT = "# Accueil\n\nBonjour\n\n---\n\n# Étapes\n\n- Un\n- Deux\n\n---\n\n![Écran](/e.png)\n\n---\n\n# Fin\n\nMerci";

    /** Four slides that say something and an empty one, second, as the editor saves them. */
    private static function deck(): string
    {
        $slide = static fn(string $id, string $title, array $more = []): array => $more + [
            'id' => $id, 'layout' => 'title-body', 'bg' => null, 'notes' => "Notes de $id", 'md' => "print-$id",
            'elements' => [
                ['id' => "{$id}_t", 'type' => 'text', 'slot' => 'heading', 'x' => 10, 'y' => 20, 'w' => 300, 'h' => 80, 'fontSize' => 40, 'html' => "<p>$title</p>"],
                ['id' => "{$id}_b", 'type' => 'text', 'slot' => 'body', 'groupId' => "grp_$id", 'html' => '<p>Texte</p>', 'spec' => (object) []],
            ],
        ];

        return (string) json_encode(['version' => 1, 'theme' => 'sage', 'slides' => [
            $slide('a', 'Accueil'),
            ['id' => 'vide', 'layout' => 'title', 'bg' => null, 'notes' => '', 'elements' => []],
            $slide('b', '&Eacute;tapes'),
            $slide('c', '', ['elements' => [['id' => 'c_i', 'type' => 'image', 'src' => '/e.png']]]),
            $slide('d', 'Fin'),
        ], 'md' => 'print'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: list<string>, 1: list<string>, 2: array<string,mixed>, 3: ?int}
     */
    private static function edit(array $input, string $text = self::TEXT, ?string $deck = ''): array
    {
        $done = SlideEdits::apply($text, $deck === '' ? self::deck() : $deck, $input);
        self::assertTrue(SlideDeck::isValid($done['deck']), $done['deck']);
        self::assertSame([$done['text'], $done['deck']], SlideDeck::split(rtrim(SlideDeck::join($done['text'], $done['deck']))));
        $design = json_decode($done['deck'], true);
        self::assertSame('', $design['md'], 'the editor compares slide by slide');
        $firsts = array_map(static fn(string $s): string => strtok($s, "\n") ?: '', SlideDeck::slides($done['text']));

        return [$firsts, array_map(static fn(array $s): string => isset($s['text']) ? '+' . strtok($s['text'], "\n") : $s['id'], $design['slides']), $design, $done['slide']];
    }

    public function testTheSlidesKeepTheirDesignWhereverTheyGo(): void
    {
        [$text, $ids, , $shown] = self::edit(['operations' => [
            ['action' => 'move', 'slide' => 5, 'title' => 'Fin', 'after' => 0],
            ['action' => 'delete', 'slide' => 1],
            ['action' => 'add', 'after' => 3, 'content_markdown' => "## Contrôle\n\nVérifier"],
            ['action' => 'add', 'after' => 3, 'content_markdown' => "# Bilan\n\nTout va\n\n---\n\n# Suite\n\nÀ venir"],
            ['action' => 'add', 'content_markdown' => '# Merci'],
        ]]);
        self::assertSame(['# Fin', '# Étapes', '# Contrôle', '# Bilan', '# Suite', '![Écran](/e.png)', '# Merci'], $text);
        self::assertSame(['d', 'vide', 'b', '+# Contrôle', '+# Bilan', '+# Suite', 'c', '+# Merci'], $ids);
        self::assertSame(1, $shown);
    }

    public function testACopyHasIdsOfItsOwn(): void
    {
        [$text, , $design] = self::edit(['operations' => [['action' => 'duplicate', 'slide' => 3]]]);
        self::assertSame(['# Accueil', '# Étapes', '# Étapes', '![Écran](/e.png)', '# Fin'], $text);
        [$b, $copy] = array_slice($design['slides'], 2, 2);
        self::assertSame([$b['notes'], $b['md'], $b['elements'][0]['x']], [$copy['notes'], $copy['md'], $copy['elements'][0]['x']]);
        self::assertNotSame($b['id'], $copy['id']);
        self::assertSame([], array_intersect(array_column($b['elements'], 'id'), array_column($copy['elements'], 'id')));
        self::assertNotSame($b['elements'][1]['groupId'], $copy['elements'][1]['groupId']);
    }

    public function testTheLook(): void
    {
        [$text, $ids, $design] = self::edit(['theme' => 'dark', 'operations' => [
            ['action' => 'update', 'slide' => 1, 'background' => '#0F172A', 'notes' => ' Sourire ', 'elements' => [
                ['id' => 'a_t', 'x' => -50, 'w' => 9000, 'font_size' => 500, 'color' => '#FFF', 'align' => 'center'],
                ['id' => 'body', 'background' => '#112233'],
            ]],
            ['action' => 'update', 'slide' => 3, 'layout' => 'two-columns', 'elements' => [['id' => 'title', 'color' => '#ff0000']]],
        ]]);
        self::assertSame(['# Accueil', '# Étapes', '![Écran](/e.png)', '# Fin'], $text);
        self::assertSame(['a', 'vide', 'b', 'c', 'd'], $ids);
        [$a, , $b] = $design['slides'];
        self::assertSame(['dark', '#0f172a', 'Sourire'], [$design['theme'], $a['bg'], $a['notes']]);
        self::assertSame([0, 1280, 140, '#fff', 'center'], [$a['elements'][0]['x'], $a['elements'][0]['w'], $a['elements'][0]['fontSize'], $a['elements'][0]['color'], $a['elements'][0]['align']]);
        self::assertSame('#112233', $a['elements'][1]['bgColor']);
        self::assertSame(['two-columns', [['on' => 'title', 'color' => '#ff0000']]], [$b['relayout'], $b['looks']]);
        self::assertStringContainsString('"spec":{}', (string) json_encode(json_decode(SlideEdits::apply(self::TEXT, self::deck(), ['theme' => 'dark'])['deck'])), 'an empty object stays one');
    }

    public function testATextWithoutADesignGetsOne(): void
    {
        [$text, $ids, $design] = self::edit(['theme' => 'editorial', 'operations' => [
            ['action' => 'update', 'slide' => 2, 'background' => '#141417', 'content_markdown' => "# Deux\n\nRéécrit"],
        ]], "# Un\n\nA\n\n---\n\n# Deux\n\nB", null);
        self::assertSame(['# Un', '# Deux'], $text);
        self::assertSame(['+# Un', '+# Deux'], $ids);
        self::assertSame(['editorial', '#141417', "# Deux\n\nRéécrit"], [$design['theme'], $design['slides'][1]['bg'], $design['slides'][1]['text']]);
    }

    public function testATextEditedAloneFindsItsSlidesAgain(): void
    {
        // Written in the page meanwhile: one slide retitled, one removed, one added at the end.
        $text = "# Bienvenue\n\nBonjour\n\n---\n\n![Écran](/e.png)\n\n---\n\n# Fin\n\nMerci\n\n---\n\n# Annexe\n\nPlus";
        [, $ids] = self::edit(['theme' => 'dark'], $text);
        self::assertSame(['a', 'vide', 'c', 'd', '+# Annexe'], $ids);
    }

    public function testAMovedSlideIsFoundByItsTitle(): void
    {
        [, $ids] = self::edit(['operations' => [['action' => 'delete', 'slide' => 2, 'title' => 'étapes']]]);
        self::assertSame(['a', 'vide', 'c', 'd'], $ids);
    }

    public function testWhatCannotBeDoneChangesNothing(): void
    {
        $refusals = [
            [],
            ['theme' => 'fluo'],
            ['operations' => [['action' => 'delete', 'slide' => 9]]],
            ['operations' => [['action' => 'delete', 'slide' => 1, 'title' => 'Inconnue']]],
            ['operations' => [['action' => 'add', 'after' => 12, 'content_markdown' => '# X']]],
            ['operations' => [['action' => 'add', 'content_markdown' => ' ']]],
            ['operations' => [['action' => 'update', 'slide' => 1, 'background' => 'url(x)']]],
            ['operations' => [['action' => 'update', 'slide' => 1, 'layout' => 'blank']]],
            ['operations' => [['action' => 'update', 'slide' => 1, 'elements' => [['id' => 'd_t', 'x' => 1]]]]],
            ['operations' => array_map(static fn(int $n): array => ['action' => 'delete', 'slide' => $n], range(1, 5))],
        ];
        foreach ($refusals as $input) {
            try {
                SlideEdits::apply(self::TEXT, self::deck(), $input);
                self::fail('Accepted: ' . json_encode($input));
            } catch (RuntimeException $refused) {
                self::assertNotSame('', $refused->getMessage());
            }
        }
    }

    public function testTheListTheAssistantReads(): void
    {
        $list = SlideEdits::outline(self::TEXT, self::deck());
        self::assertStringStartsWith("Thème : sage\n1. Accueil — title-body\n   notes : Notes de a\n   - a_t texte x10 y20 300×80 40px « Accueil »", $list);
        self::assertStringContainsString("\n2. (sans titre) — title, vide", $list);
        self::assertStringContainsString("\n4. (sans titre)", $list);
        self::assertSame("Thème : minimal\n1. Un\n2. Deux", SlideEdits::outline("# Un\n\n---\n\n# Deux", null));
    }
}

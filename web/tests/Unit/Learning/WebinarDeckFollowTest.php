<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use Learning\Application\WebinarDeckService;
use Learning\Application\WebinarSchedule;
use PHPUnit\Framework\TestCase;

/** What the host says once its presentation is published again. */
final class WebinarDeckFollowTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function page(int $n, string $text, string $script = '', bool $machine = true): array
    {
        return ['page' => $n, 'title' => "T$n", 'extracted_text' => $text, 'speaker_script' => $script, 'duration_sec' => 77, 'audio_key' => "k$n"]
            + ($machine ? ['script_hash' => WebinarSchedule::scriptHash($script)] : []);
    }

    /** @return list<array{page:int,title:string,extracted_text:string}> */
    private static function pages(string ...$texts): array
    {
        return array_map(static fn(int $i, string $text): array => ['page' => $i + 1, 'title' => "N$text", 'extracted_text' => $text], array_keys($texts), $texts);
    }

    public function testEachSlideKeepsWhatIsStillTrueAndWhatWasEditedByHand(): void
    {
        $next = WebinarDeckService::followScripts(
            [self::page(1, 'un', 'Rédigé un'), self::page(2, 'deux', 'Rédigé deux'), self::page(3, 'trois', 'À la main', false), self::page(4, 'quatre', 'Note 4')],
            self::pages('un', 'deux', 'trois', 'quatre', 'cinq'),
            ['ids' => ['a', 'b', 'c', 'd', 'e'], 'notes' => ['', '', '', 'Note 4', '']],
            self::pages('cinq', 'trois changé', 'deux changé', 'neuf', 'un', 'quatre'),
            ['ids' => ['e', 'c', 'b', 'z', 'a', 'd'], 'notes' => ['', '', '', '', '', 'Autre note']],
        );

        self::assertSame([2, 3, 4, 5, 6], array_keys($next), 'the slide taken out of the session stays out');
        self::assertSame([2 => 'À la main', 3 => null, 4 => null, 5 => 'Rédigé un', 6 => 'Autre note'], array_map(static fn(array $p): ?string => $p['speaker_script'], $next));
        // The recorded voice goes with a script that did not change, and with no other.
        self::assertSame([2 => 'k3', 3 => null, 4 => null, 5 => 'k1', 6 => null], array_map(static fn(array $p): ?string => $p['audio_key'] ?? null, $next));
        self::assertSame(['page' => 5, 'title' => 'T1', 'duration_sec' => 77], array_intersect_key($next[5], ['page' => 1, 'title' => 1, 'duration_sec' => 1]));
        self::assertSame(['trois changé', 'Ntrois changé'], [$next[2]['extracted_text'], $next[2]['title']]);
    }

    public function testSlidesWithoutAnIdAreFoundByTheirText(): void
    {
        $next = WebinarDeckService::followScripts(
            [self::page(1, 'un', 'Rédigé un'), self::page(2, 'deux', '', false)],
            self::pages('un', 'deux'),
            ['ids' => [], 'notes' => []],
            self::pages('neuf', 'un', 'deux'),
            ['ids' => [], 'notes' => []],
        );
        self::assertSame([1 => null, 2 => 'Rédigé un', 3 => ''], array_map(static fn(array $p): ?string => $p['speaker_script'], $next), 'a slide left silent by hand stays silent');
    }
}

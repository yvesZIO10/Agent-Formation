<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\EventStream\Streamer;

/**
 * One event must always come out as exactly one `data:` line.
 *
 * The browser's EventSource parser joins the `data:` lines of a frame with a
 * real newline. A frame split mid-payload therefore hands JSON.parse a string
 * containing a raw control character, and the whole generation dies with
 * « Bad control character in string literal in JSON ».
 *
 * That is what happened: the frame was split with `preg_split('/\R/', …)` — no
 * `u` modifier, so PCRE worked byte by byte and treated 0x85 (NEL) as a line
 * break. 0x85 is the last byte of ✅ U+2705, which models scatter through bullet
 * lists, so the split cut straight through the middle of the character.
 *
 * json_encode escapes U+0000–U+001F but not U+0085/U+2028/U+2029 — JSON treats
 * those as ordinary characters — and JSON_UNESCAPED_UNICODE emits them raw.
 * They are escaped explicitly before the frame is written.
 */
class StreamerFramingTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function payloadProvider(): array
    {
        return [
            'white heavy check mark' => ["Avantages :\n\u{2705} plus rapide"],
            'leftwards arrow' => ["\u{2B05} retour"],
            'father christmas' => ["\u{1F385} decembre"],
            'next line' => ["avant\u{0085}apres"],
            'line separator' => ["avant\u{2028}apres"],
            'paragraph separator' => ["avant\u{2029}apres"],
            'ordinary newline' => ["avant\napres"],
            'ordinary emoji' => ["bravo \u{1F600}"],
            'carriage return' => ["avant\r\napres"],
            'accents' => ['éàçùôî — « guillemets »'],
        ];
    }

    /**
     * @dataProvider payloadProvider
     */
    public function testAnEventIsWrittenAsASingleDataLine(string $content): void
    {
        $lines = $this->dataLines(['content' => $content]);

        $this->assertCount(
            1,
            $lines,
            'The frame was split across ' . count($lines) . ' data lines. The '
                . 'browser rejoins them with a newline, which breaks JSON.parse.'
        );
    }

    /**
     * @dataProvider payloadProvider
     */
    public function testThePayloadSurvivesUnchanged(string $content): void
    {
        // Escaping the separators must not be allowed to become stripping them.
        $lines = $this->dataLines(['content' => $content]);
        $decoded = json_decode(substr($lines[0], strlen('data: ')), true);

        $this->assertIsArray($decoded);
        $this->assertSame($content, $decoded['content']);
    }

    public function testTheEventNameCannotForgeAFrame(): void
    {
        $raw = $this->write("chunk\ndata: {\"forged\":true}", ['content' => 'x']);

        // The newlines are stripped, so the injected text stays stuck to the
        // event name — a name the client dispatches on and does not recognise —
        // instead of becoming a data line of its own.
        $lines = array_values(array_filter(
            explode("\n", $raw),
            static fn(string $line): bool => str_starts_with($line, 'data: ')
        ));

        $this->assertCount(1, $lines);
        $this->assertSame('data: {"content":"x"}', $lines[0]);
    }

    /**
     * @param array<string,mixed> $payload
     *
     * @return list<string>
     */
    private function dataLines(array $payload): array
    {
        $lines = array_values(array_filter(
            explode("\n", $this->write('chunk', $payload)),
            static fn(string $line): bool => str_starts_with($line, 'data: ')
        ));

        $this->assertNotEmpty($lines);

        return $lines;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function write(string $event, array $payload): string
    {
        $streamer = new Streamer();

        ob_start();

        try {
            $streamer->sendEvent($event, $payload, 'test');
        } finally {
            $raw = (string) ob_get_clean();
        }

        return str_replace("\r\n", "\n", $raw);
    }
}

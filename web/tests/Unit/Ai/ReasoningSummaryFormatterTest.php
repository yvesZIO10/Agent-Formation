<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\ReasoningSummaryFormatter;
use PHPUnit\Framework\TestCase;

final class ReasoningSummaryFormatterTest extends TestCase
{
    /**
     * @dataProvider markdownSummaries
     */
    public function testSummaryIsPlainText(string $reasoning, string $expected): void
    {
        self::assertSame($expected, ReasoningSummaryFormatter::summarize($reasoning));
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function markdownSummaries(): iterable
    {
        yield 'bold heading from provider reasoning' => [
            "**Refining the French Phrase** I'm currently focusing on a smoother draft.",
            'Refining the French Phrase',
        ];

        yield 'heading, link and inline code' => [
            '# Checking [the source](https://example.test) with `care`.',
            'Checking the source with care.',
        ];

        yield 'quoted sentence' => [
            '> **Checking facts.** More private detail follows.',
            'Checking facts.',
        ];
    }

    public function testSummaryIsTruncatedWithoutMarkdownMarkers(): void
    {
        $summary = ReasoningSummaryFormatter::summarize(
            '**' . str_repeat('long reasoning title ', 10) . '**',
            50
        );

        self::assertLessThanOrEqual(50, mb_strlen($summary));
        self::assertStringEndsWith('...', $summary);
        self::assertStringNotContainsString('**', $summary);
    }
}

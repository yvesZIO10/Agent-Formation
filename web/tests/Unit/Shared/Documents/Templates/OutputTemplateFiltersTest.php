<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Documents\Templates;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Documents\Templates\HtmlOutputTemplateRenderer;
use Shared\Infrastructure\Documents\Templates\OutputTemplateFilters;

final class OutputTemplateFiltersTest extends TestCase
{
    /**
     * @dataProvider formatted
     */
    public function testItFormatsAValueForALayout(
        string $value,
        string $spec,
        string $locale,
        string $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->normalize((new OutputTemplateFilters())->apply($value, $spec, $locale))
        );
    }

    /** @return iterable<string,array{string,string,string,string}> */
    public function formatted(): iterable
    {
        yield 'a date in French' => ['2026-03-14', '| date:long', 'fr-FR', '14 mars 2026'];
        yield 'a date in English' => ['2026-03-14', '| date:long', 'en_US', 'March 14, 2026'];
        yield 'a date pinned to ISO' => ['14/03/2026', '| date:iso', 'fr-FR', '2026-03-14'];
        yield 'an amount' => ['1250.5', '| currency:EUR', 'fr-FR', '1 250,50 €'];
        yield 'an amount already punctuated' => ['1 250,50', '| currency:EUR', 'fr-FR', '1 250,50 €'];
        yield 'a rounded number' => ['1250.456', '| number:2', 'fr-FR', '1 250,46'];
        yield 'upper case' => ['Acme & fils', '| upper', 'fr-FR', 'ACME & FILS'];
        yield 'a fallback on empty' => ['', '| default:Néant', 'fr-FR', 'Néant'];
        yield 'no fallback when filled' => ['Acme', '| default:Néant', 'fr-FR', 'Acme'];
        yield 'filters in sequence' => ['  acme  ', '| trim | upper', 'fr-FR', 'ACME'];
        yield 'no filter at all' => ['Acme', '', 'fr-FR', 'Acme'];
        yield 'a value that fits its room' => ['Kaffa', '| max:10', 'fr-FR', 'Kaffa'];
        yield 'a value cut at a word' => ['Campagne de brand content narrative', '| max:20', 'fr-FR', 'Campagne de brand…'];
        yield 'a cut that keeps accented letters whole' => ['Le sœur Anne arrive demain', '| max:6', 'fr-FR', 'Le sœ…'];
    }

    /**
     * @dataProvider unhandled
     */
    public function testAFilterNeverDestroysAValueItCannotHandle(
        string $value,
        string $spec,
    ): void {
        // Printing a value unformatted is a disappointment. Losing it because
        // it was not the shape a filter expected is a broken document.
        self::assertSame(
            $value,
            (new OutputTemplateFilters())->apply($value, $spec, 'fr-FR')
        );
    }

    /** @return iterable<string,array{string,string}> */
    public function unhandled(): iterable
    {
        yield 'a date filter on prose' => ['à convenir', '| date:long'];
        yield 'a currency filter on prose' => ['sur devis', '| currency:EUR'];
        yield 'a number filter on prose' => ['quelques-uns', '| number:2'];
        yield 'a filter nobody implemented' => ['Acme', '| sideways'];
    }

    public function testARendererAppliesTheFilterWrittenInTheTemplate(): void
    {
        $result = (new HtmlOutputTemplateRenderer())->render(
            '<p>${client_name | upper}</p>'
            . '<table><tr><td>${line_items.amount | currency:EUR}</td></tr></table>',
            'Export',
            ['client_name' => 'Acme'],
            ['line_items' => [['amount' => '1250.5']]],
            'fr-FR'
        );

        $html = $this->normalize($result->getContent());

        self::assertStringContainsString('<p>ACME</p>', $html);
        self::assertStringContainsString('1 250,50 €', $html);
    }

    /** Intl uses a narrow no-break space; tests should not depend on which. */
    private function normalize(string $value): string
    {
        return str_replace(["\u{202F}", "\u{00A0}"], ' ', $value);
    }
}

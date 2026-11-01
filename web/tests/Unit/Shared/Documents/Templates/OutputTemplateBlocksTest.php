<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Documents\Templates;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Documents\Templates\HtmlOutputTemplateRenderer;
use Shared\Infrastructure\Documents\Templates\OutputTemplateBlocks;
use Shared\Infrastructure\Documents\Templates\OutputTemplateInventory;
use Shared\Infrastructure\Documents\Templates\UnreadableOutputTemplateException;
use Shared\Infrastructure\Documents\Templates\UnreadableOutputTemplateReason;

/**
 * A condition is a loop repeated zero or one time. These cases check that the
 * single primitive really does cover both, and that everything it cannot do is
 * refused rather than approximated.
 */
final class OutputTemplateBlocksTest extends TestCase
{
    /**
     * @dataProvider counted
     * @param array<string,string> $scalars
     * @param array<string,array<int,array<string,string>>> $collections
     */
    public function testHowManyTimesABlockIsRendered(
        string $directive,
        string $name,
        array $scalars,
        array $collections,
        int $expected,
    ): void {
        self::assertSame(
            $expected,
            OutputTemplateBlocks::count($directive, $name, $scalars, $collections)
        );
    }

    /** @return iterable<string,array{string,string,array,array,int}> */
    public function counted(): iterable
    {
        $rows = ['line_items' => [['label' => 'a'], ['label' => 'b']]];

        yield 'each over rows' => ['each', 'line_items', [], $rows, 2];
        yield 'each over nothing' => ['each', 'line_items', [], [], 0];
        yield 'if on a filled field' => ['if', 'signed_at', ['signed_at' => '2026-03-14'], [], 1];
        yield 'if on an empty field' => ['if', 'signed_at', ['signed_at' => '  '], [], 0];
        yield 'if on a missing field' => ['if', 'signed_at', [], [], 0];
        yield 'unless mirrors if' => ['unless', 'signed_at', ['signed_at' => '2026-03-14'], [], 0];
        yield 'unless on empty' => ['unless', 'signed_at', [], [], 1];
    }

    public function testHtmlRepeatsAndDropsRegions(): void
    {
        $html = (new HtmlOutputTemplateRenderer())->render(
            '${if:signed_at}<p>Signé le ${signed_at}.</p>${/if:signed_at}'
            . '${unless:signed_at}<p>En attente.</p>${/unless:signed_at}'
            . '<ul>${each:line_items}<li>${line_items.label}</li>${/each:line_items}</ul>',
            'Export',
            ['signed_at' => ''],
            ['line_items' => [['label' => 'Audit'], ['label' => 'Refonte']]]
        )->getContent();

        self::assertStringNotContainsString('Signé le', $html);
        self::assertStringContainsString('<p>En attente.</p>', $html);
        self::assertSame('<ul><li>Audit</li><li>Refonte</li></ul>', substr($html, strpos($html, '<ul>')));

        // No marker survives into the delivered document.
        self::assertStringNotContainsString('${', $html);
    }

    public function testTheInventoryListsBlocks(): void
    {
        $inventory = (new OutputTemplateInventory())->analyze(
            '${if:signed_at}Signé le ${signed_at}.${/if:signed_at}'
            . '${each:line_items}${line_items.label}${/each:line_items}',
            'html'
        );

        self::assertSame(
            [
                ['directive' => 'if', 'name' => 'signed_at'],
                ['directive' => 'each', 'name' => 'line_items'],
            ],
            $inventory['blocks']
        );

        // A marker is not a field, but a field written inside a block still
        // is one: the form must be able to supply it.
        self::assertSame(['signed_at'], $inventory['fields']);
    }

    /**
     * @dataProvider refused
     */
    public function testAGabaritTheEngineCannotRenderIsRefused(
        string $contents,
        string $format,
        UnreadableOutputTemplateReason $reason,
    ): void {
        try {
            (new OutputTemplateInventory())->analyze($contents, $format);
            self::fail('The template should have been refused.');
        } catch (UnreadableOutputTemplateException $error) {
            self::assertSame($reason, $error->reason);
        }
    }

    /** @return iterable<string,array{string,string,UnreadableOutputTemplateReason}> */
    public function refused(): iterable
    {
        yield 'a block never closed' => [
            '${each:line_items}<li>x</li>',
            'html',
            UnreadableOutputTemplateReason::UNBALANCED_BLOCK,
        ];

        yield 'a block closed by another' => [
            '${each:line_items}x${/if:line_items}',
            'html',
            UnreadableOutputTemplateReason::UNBALANCED_BLOCK,
        ];

        yield 'a closing marker on its own' => [
            'x${/each:line_items}',
            'html',
            UnreadableOutputTemplateReason::UNBALANCED_BLOCK,
        ];

        // One level only, and said so precisely: the author is told it is the
        // nesting that is refused, not that their markers are mismatched.
        yield 'a block inside a block' => [
            '${each:lots}${each:tasks}x${/each:tasks}${/each:lots}',
            'html',
            UnreadableOutputTemplateReason::NESTED_BLOCK,
        ];
    }
}

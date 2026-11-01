<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `|raw` inside an inline x-data attribute breaks the page as soon as the
 * data is not empty.
 *
 * The project's own pattern is safe: the expression is built in a
 * `{% set xdata %}` block with `|raw`, and the layout writes it out through
 * `|e('html_attr')`. Writing `x-data="{{ something|json_encode|raw }}"`
 * straight into an attribute skips that escaping, so the first double quote
 * of the JSON closes the attribute. It renders fine while the value is `[]`
 * and breaks the moment a real row exists — which is exactly how it reached
 * production on the Composio settings screen.
 */
final class InlineAlpineDataEscapingTest extends TestCase
{
    public function testNoTemplateWritesRawDataStraightIntoAnXDataAttribute(): void
    {
        $offenders = [];

        foreach ($this->templates() as $path => $source) {
            preg_match_all('/x-data="([^"]*)"/', $source, $matches);

            foreach ($matches[1] as $expression) {
                if (str_contains($expression, '|raw')) {
                    $offenders[] = $path;
                    break;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Build the expression in {% set xdata %}, or drop |raw so Twig escapes it.',
        );
    }

    /** @return iterable<string,string> */
    private function templates(): iterable
    {
        $root = dirname(__DIR__, 3) . '/resources/views';

        /** @var SplFileInfo $file */
        foreach (
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
            ) as $file
        ) {
            if ($file->isFile() && $file->getExtension() === 'twig') {
                yield str_replace($root . DIRECTORY_SEPARATOR, '', $file->getPathname())
                    => (string) file_get_contents($file->getPathname());
            }
        }
    }
}

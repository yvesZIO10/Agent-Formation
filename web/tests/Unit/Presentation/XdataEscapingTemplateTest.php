<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * base.twig escapes the whole <body> x-data attribute (e('html_attr')), where
 * Portia prints it as it is. JSON in an xdata block must therefore be
 * |raw, or Alpine reads &quot; and the page's component never starts --
 * which is what the 5.1 Connectors screens did (k11).
 */
final class XdataEscapingTemplateTest extends TestCase
{
    public function testJsonInAnXdataBlockIsPrintedRaw(): void
    {
        $views = dirname(__DIR__, 3) . '/resources/views';
        $offenders = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($views)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'twig') { continue; }
            $source = (string) file_get_contents($file->getPathname());
            // A snippet that prints its own xdata ({{ xdata }}, escaped once) needs no |raw.
            if (str_contains($source, '{{ xdata }}')) { continue; }
            preg_match_all('/{%\s*set xdata\s*%}(.*?){%\s*endset\s*%}/s', $source, $blocks);
            foreach ($blocks[1] as $block) {
                if (preg_match('/json_encode(\(\))?(?!(\(\))?\|raw)/', $block)) {
                    $offenders[] = substr($file->getPathname(), strlen($views));
                }
            }
        }

        self::assertSame([], $offenders);
    }
}

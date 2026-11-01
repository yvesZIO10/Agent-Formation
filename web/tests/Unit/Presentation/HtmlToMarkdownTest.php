<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\TestCase;
use Presentation\Services\HtmlToMarkdown;

final class HtmlToMarkdownTest extends TestCase
{
    public function testAnImportedPageKeepsItsStructure(): void
    {
        $markdown = (new HtmlToMarkdown())->convert('<html><head><title>x</title><style>p{}</style></head><body>'
            . '<h1>Brief</h1><p>Le <strong>client</strong> veut une <em>vidéo</em>, <u>vite</u>.</p>'
            . '<ul><li>Format 16:9</li><li>Durée <b>30 s</b><ol><li>Accroche</li></ol></li></ul>'
            . '<table><tr><th>Poste</th><th>Prix</th></tr><tr><td>Tournage</td><td>2 000 €</td></tr></table>'
            . '<blockquote><p>Une citation</p></blockquote><p>Voir <a href="https://example.com">le site</a>.</p></body></html>');

        self::assertSame(implode("\n", [
            '# Brief', '',
            'Le **client** veut une *vidéo*, <u>vite</u>.', '',
            '- Format 16:9', '- Durée **30 s**', '    1. Accroche', '',
            '| Poste | Prix |', '| --- | --- |', '| Tournage | 2 000 € |', '',
            '> Une citation', '',
            'Voir [le site](https://example.com).',
        ]), $markdown);
    }

    public function testATableWithoutHeadingsGetsAnEmptyHeaderRow(): void
    {
        self::assertSame("|  |  |\n| --- | --- |\n| a | b |", (new HtmlToMarkdown())->convert('<table><tr><td>a</td><td>b</td></tr></table>'));
    }

    public function testAWordFileKeepsItsHeadingsBoldAndTables(): void
    {
        $word = new PhpWord();
        $word->addTitleStyle(1, ['bold' => true]);
        $section = $word->addSection();
        $section->addTitle('Compte rendu', 1);
        $run = $section->addTextRun();
        $run->addText('Décision : ');
        $run->addText('valider', ['bold' => true]);
        $table = $section->addTable();
        $table->addRow(); $table->addCell()->addText('Lot'); $table->addCell()->addText('Statut');
        $table->addRow(); $table->addCell()->addText('Vidéo'); $table->addCell()->addText('Fait');

        $markdown = (new HtmlToMarkdown())->convert((string) IOFactory::createWriter($word, 'HTML')->getContent());

        self::assertStringContainsString('# Compte rendu', $markdown);
        self::assertStringContainsString('Décision : **valider**', $markdown);
        self::assertStringContainsString('| Vidéo | Fait |', $markdown);
    }
}

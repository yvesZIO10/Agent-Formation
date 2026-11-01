<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\EditorDocumentFormatter;
use PHPUnit\Framework\TestCase;

final class EditorDocumentFormatterTest extends TestCase
{
    public function testMarkdownTableBecomesEditorTableBlock(): void
    {
        $formatter = new EditorDocumentFormatter();

        $value = $formatter->markdownToEditorValue(implode("\n", [
            '# Action items',
            '',
            '| Action | Owner | Due date | Evidence / timestamp |',
            '| --- | --- | --- | --- |',
            '| Define the target audience | Non precise | Non precise | [00:00] |',
            '| Recruit ambassadors | Non precise | Non precise | [00:29] |',
        ]));

        self::assertSame('header', $value['blocks'][0]['type']);
        self::assertSame('table', $value['blocks'][1]['type']);
        self::assertSame([
            ['Action', 'Owner', 'Due date', 'Evidence / timestamp'],
            ['Define the target audience', 'Non precise', 'Non precise', '[00:00]'],
            ['Recruit ambassadors', 'Non precise', 'Non precise', '[00:29]'],
        ], $value['blocks'][1]['data']['content']);
    }

    public function testMarkdownTableRoundTripsThroughEditorValue(): void
    {
        $formatter = new EditorDocumentFormatter();
        $markdown = implode("\n", [
            '| Action | Owner |',
            '| --- | --- |',
            '| Send **proposal** | Alice |',
        ]);

        $roundTrip = $formatter->editorValueToMarkdown(
            $formatter->markdownToEditorValue($markdown)
        );

        self::assertStringContainsString('| Action | Owner |', $roundTrip);
        self::assertStringContainsString('| Send **proposal** | Alice |', $roundTrip);
    }

    public function testTemplateLinesKeepTheirHintUntilWrittenAndStayOutOfTheMarkdown(): void
    {
        $formatter = new EditorDocumentFormatter();

        $value = $formatter->normalizeEditorValue(['blocks' => [
            ['id' => 't', 'type' => 'header', 'data' => ['text' => '', 'level' => 1, 'hint' => 'Project name']],
            ['id' => 'h', 'type' => 'paragraph', 'data' => ['text' => '', 'hint' => 'Why now']],
            ['id' => 'w', 'type' => 'paragraph', 'data' => ['text' => 'Written', 'hint' => 'Goals']],
            ['id' => 'b', 'type' => 'paragraph', 'data' => ['text' => '']],
        ]]);

        self::assertSame(['t', 'h', 'w'], array_column($value['blocks'], 'id'));
        self::assertSame('Project name', $value['blocks'][0]['data']['hint']);
        self::assertSame(['text' => 'Written'], $value['blocks'][2]['data']);
        self::assertSame('Written', $formatter->editorValueToMarkdown($value));
    }

    public function testAChartKeepsItsTableKindAndColumnsAndAddsNothingToTheMarkdown(): void
    {
        $formatter = new EditorDocumentFormatter();
        $value = $formatter->normalizeEditorValue(['blocks' => [
            ['id' => 't', 'type' => 'table', 'data' => ['withHeadings' => true, 'content' => [['Poste', 'Budget'], ['Musique', '2 000 €']]]],
            ['id' => 'c', 'type' => 'chart', 'data' => ['source' => 't', 'kind' => 'pie', 'values' => [1, 'x', 80], 'script' => '<x>']],
            ['id' => 'd', 'type' => 'chart', 'data' => ['kind' => 'bar']],
        ]]);

        // Same fields as in the page (e11); a chart without its table is dropped.
        self::assertSame(['t', 'c'], array_column($value['blocks'], 'id'));
        self::assertSame(['source' => 't', 'kind' => 'pie', 'values' => [1]], $value['blocks'][1]['data']);
        self::assertStringNotContainsString('chart', $formatter->editorValueToMarkdown($value));
    }

    public function testThePagesInstructionsAreKeptForTheAiAndLeftOutOfItsMarkdown(): void
    {
        $formatter = new EditorDocumentFormatter();
        $document = \Tests\Support\Fixtures::document(...\array_reverse(\Tests\Support\Fixtures::userAndWorkspace()), title: 'Script');

        $value = $formatter->normalizeEditorValue(['blocks' => [
            ['id' => 'i', 'type' => 'instructions', 'data' => ['text' => 'Signe toujours<br>« L’équipe Dunia »', 'collapsed' => 1]],
            ['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Le script.']],
            ['id' => 'e', 'type' => 'instructions', 'data' => ['text' => '  ']],
            ['id' => 'a', 'type' => 'action', 'data' => ['text' => 'Résume les retours du client', 'extra' => 'x']],
        ]]);
        $document->setEditorValue($value);

        // An action of the page (e14) is kept with its request only, and is not the page's content either.
        // A blank one stays: just placed, not yet written (r29); the AI skips it.
        self::assertSame(['i', 'p', 'e', 'a'], array_column($value['blocks'], 'id'));
        self::assertSame(['text' => 'Résume les retours du client'], $value['blocks'][3]['data']);
        self::assertSame(['text' => 'Signe toujours<br>« L’équipe Dunia »', 'collapsed' => true], $value['blocks'][0]['data']);
        self::assertSame('Le script.', $formatter->editorValueToMarkdown($value));
        self::assertSame(
            "This page's instructions (they come first):\nSigne toujours\n« L’équipe Dunia »",
            (new \Ai\Application\Services\DocumentInstructions())->prompt($document)
        );
    }

    public function testMediaBlocksKeepTheirCardFieldsSafeLinksAndShowInMarkdown(): void
    {
        $formatter = new EditorDocumentFormatter();

        $value = $formatter->normalizeEditorValue(['blocks' => [
            ['id' => 'i', 'type' => 'avataworkAsset', 'data' => [
                'asset_id' => 'library:abc', 'library_item_id' => 'abc', 'asset_type' => 'image', 'presentation_mode' => 'media',
                'title' => 'Visuel [Dunia]', 'caption' => 'Abidjan', 'preview_url' => 'https://cdn.example/a.png', 'width' => '1080',
                'snapshot' => ['metadata' => ['text' => 'not kept']], 'onerror' => 'alert(1)',
            ]],
            ['id' => 'v', 'type' => 'avataworkAsset', 'data' => [
                'asset_id' => 'link:1', 'asset_type' => 'video', 'title' => 'Plan 1',
                'preview_url' => 'javascript:alert(1)', 'thumbnail_url' => '//evil.example/x.png',
            ]],
            ['id' => 'x', 'type' => 'avataworkAsset', 'data' => ['title' => 'Nothing to show']],
            ['id' => 'w', 'type' => 'avataworkAsset', 'data' => [
                'asset_id' => 'library:01a0f6b7-22d0-7209-bffb-346fbff2bfc7', 'asset_type' => 'image', 'title' => 'Bissap',
                'versions' => ['01a0f6b7-22d0-7209-bffb-346fbff2bfc6', '01a0f6b7-22d0-7209-bffb-346fbff2bfc7', 'not-an-id', ['x'], '01a0f6b7-22d0-7209-bffb-346fbff2bfc6'],
            ]],
        ]]);

        self::assertSame(['i', 'v', 'w'], array_column($value['blocks'], 'id'));
        // The versions a block has shown: ids only, once each (e10).
        self::assertSame(['01a0f6b7-22d0-7209-bffb-346fbff2bfc6', '01a0f6b7-22d0-7209-bffb-346fbff2bfc7'], $value['blocks'][2]['data']['versions']);
        self::assertSame([
            'asset_id' => 'library:abc', 'library_item_id' => 'abc', 'asset_type' => 'image', 'presentation_mode' => 'media',
            'title' => 'Visuel [Dunia]', 'caption' => 'Abidjan', 'preview_url' => 'https://cdn.example/a.png', 'width' => 1080,
        ], $value['blocks'][0]['data']);
        self::assertArrayNotHasKey('preview_url', $value['blocks'][1]['data']);
        self::assertArrayNotHasKey('thumbnail_url', $value['blocks'][1]['data']);
        self::assertSame("![Visuel Dunia](https://cdn.example/a.png)\n\nPlan 1\n\nBissap", $formatter->editorValueToMarkdown($value));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\EditorInlineMarkupConverter;
use PHPUnit\Framework\TestCase;

/** An AI's or a Routine's writing is stored in the editor's own markup (Tiptap), as the person's is. */
final class EditorInlineMarkupConverterTest extends TestCase
{
    public function testBoldAndItalicTakeTheEditorsTagsAndComeBackAsTheSameMarkdown(): void
    {
        $converter = new EditorInlineMarkupConverter();
        $html = $converter->markdownToHtml('**Budget** : *à préciser* <b>');

        self::assertSame('<strong>Budget</strong> : <em>à préciser</em> &lt;b&gt;', $html);
        self::assertSame('**Budget** : *à préciser*', $converter->htmlToMarkdown($converter->markdownToHtml('**Budget** : *à préciser*')));
    }
}

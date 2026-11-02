<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Markdown;

use League\CommonMark\CommonMarkConverter;

/**
 * Markdown to HTML, for text a model wrote.
 *
 * CommonMark's own defaults pass raw HTML and unsafe links straight through,
 * which is fine for trusted input and wrong for everything a model produces:
 * a knowledge source or an imported web page can put markup in its mouth, and
 * an exported document is opened later, elsewhere, by someone else.
 */
class SafeMarkdownRenderer
{
    private CommonMarkConverter $converter;

    public function __construct()
    {
        $this->converter = new CommonMarkConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    public function toHtml(?string $markdown): string
    {
        $markdown = trim((string) $markdown);

        if ($markdown === '') {
            return '';
        }

        return (string) $this->converter->convert($markdown)->getContent();
    }
}

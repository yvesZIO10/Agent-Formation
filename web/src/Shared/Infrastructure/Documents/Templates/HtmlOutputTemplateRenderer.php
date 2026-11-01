<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

class HtmlOutputTemplateRenderer implements OutputTemplateRendererInterface
{
    public function __construct(
        private OutputTemplateFilters $filters = new OutputTemplateFilters(),
    ) {
    }

    public function render(
        string $templateContents,
        string $downloadName,
        array $scalars,
        array $collections = [],
        string $locale = OutputTemplateFilters::DEFAULT_LOCALE,
    ): TemplateRenderResult {
        // Blocks first: a region that is dropped never reaches the row and
        // token passes below, and a region that repeats brings its own row
        // context with it.
        $templateContents = $this->expandBlocks($templateContents, $scalars, $collections, $locale);

        $rendered = $this->replaceRows(
            $templateContents,
            function (string $rowTemplate) use ($collections, $scalars, $locale): string {
                preg_match_all(OutputTemplateSyntax::COLLECTION, $rowTemplate, $placeholders, PREG_SET_ORDER);

                if ($placeholders === []) {
                    return $this->replaceScalarTokens($rowTemplate, $scalars, $locale);
                }

                $collectionNames = array_values(array_unique(array_map(
                    static fn(array $placeholder): string => $placeholder[1],
                    $placeholders
                )));

                if (count($collectionNames) !== 1) {
                    return $this->replaceScalarTokens($rowTemplate, $scalars, $locale);
                }

                $collection = $collectionNames[0];
                $rows = $collections[$collection] ?? null;
                if ($rows === null) {
                    return $this->replaceScalarTokens($rowTemplate, $scalars, $locale);
                }

                if ($rows === []) {
                    return '';
                }

                $buffer = '';
                foreach ($rows as $row) {
                    $buffer .= $this->replaceCollectionTokens(
                        $this->replaceScalarTokens($rowTemplate, $scalars, $locale),
                        $collection,
                        $row,
                        $locale
                    );
                }

                return $buffer;
            }
        );

        $rendered = $this->replaceScalarTokens($rendered, $scalars, $locale);

        return new TemplateRenderResult($rendered, $downloadName . '.html');
    }

    /**
     * Renders every block the number of times its data calls for.
     *
     * An `each` copy carries its own row, written into the copy as ordinary
     * `${collection.column}` tokens so the rest of the pass fills it without
     * knowing a block was ever there. An `if` that resolves to zero simply
     * leaves nothing behind, markers included.
     *
     * @param array<string,string> $scalars
     * @param array<string,array<int,array<string,string>>> $collections
     */
    private function expandBlocks(
        string $html,
        array $scalars,
        array $collections,
        string $locale,
    ): string
    {
        $offset = 0;

        while (($block = OutputTemplateBlocks::first($html, $offset)) !== null) {
            $inner = substr($html, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
            $times = OutputTemplateBlocks::count(
                $block['directive'],
                $block['name'],
                $scalars,
                $collections
            );

            $expanded = '';
            for ($index = 0; $index < $times; $index++) {
                $expanded .= $block['directive'] === 'each'
                    ? $this->replaceCollectionTokens(
                        $inner,
                        $block['name'],
                        $collections[$block['name']][$index] ?? [],
                        $locale
                    )
                    : $inner;
            }

            $html = substr($html, 0, $block['start']) . $expanded . substr($html, $block['end']);
            $offset = $block['start'] + strlen($expanded);
        }

        return $html;
    }

    /**
     * Hands each top-level table row to $render, nesting included.
     *
     * A non-greedy `<tr>…</tr>` expression stopped at the first closing tag it
     * met, so a table inside a cell cut the outer row in half and the markup
     * came out broken. Depth is counted instead, and the surrounding markup is
     * passed through untouched — the document is the author's, not ours to
     * reformat.
     *
     * @param callable(string):string $render
     */
    private function replaceRows(string $html, callable $render): string
    {
        $out = '';
        $offset = 0;

        while (preg_match('/<tr\b[^>]*>/i', $html, $open, PREG_OFFSET_CAPTURE, $offset)) {
            $start = (int) $open[0][1];
            $cursor = $start + strlen($open[0][0]);
            $depth = 1;

            while (
                $depth > 0
                && preg_match('/<(\/?)tr\b[^>]*>/i', $html, $tag, PREG_OFFSET_CAPTURE, $cursor)
            ) {
                $depth += $tag[1][0] === '/' ? -1 : 1;
                $cursor = (int) $tag[0][1] + strlen($tag[0][0]);
            }

            if ($depth > 0) {
                // Unbalanced markup: leave the rest of the document alone.
                break;
            }

            $out .= substr($html, $offset, $start - $offset)
                . $render(substr($html, $start, $cursor - $start));
            $offset = $cursor;
        }

        return $out . substr($html, $offset);
    }

    /**
     * @param array<string,string> $scalars
     */
    private function replaceScalarTokens(string $template, array $scalars, string $locale): string
    {
        return preg_replace_callback(
            OutputTemplateSyntax::SCALAR,
            function (array $matches) use ($scalars, $locale): string {
                $key = $matches[1];
                $value = $this->filters->apply(
                    $scalars[$key] ?? '',
                    $matches[2] ?? '',
                    $locale
                );

                // The only token carrying markup on purpose, and it has
                // already been stripped of anything unsafe upstream.
                return $key === 'document_html'
                    ? $value
                    : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            },
            $template
        ) ?? $template;
    }

    /**
     * @param array<string,string> $row
     */
    private function replaceCollectionTokens(
        string $template,
        string $collection,
        array $row,
        string $locale,
    ): string {
        return preg_replace_callback(
            OutputTemplateSyntax::columnsOf($collection),
            function (array $matches) use ($row, $locale): string {
                return htmlspecialchars(
                    $this->filters->apply(
                        $row[$matches[1]] ?? '',
                        $matches[2] ?? '',
                        $locale
                    ),
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                );
            },
            $template
        ) ?? $template;
    }
}

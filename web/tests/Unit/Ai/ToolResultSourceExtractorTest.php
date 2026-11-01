<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\ToolResultSourceExtractor;
use PHPUnit\Framework\TestCase;

/**
 * The source list is built from what the tools returned, not from what the
 * model typed.
 *
 * Every attempt to have the model write its own sources produced something
 * unusable: bare titles with no URL, an invented `[S1]` marker nothing
 * rendered, then a grouped `[^1, ^3, ^4]` that is not valid footnote syntax and
 * came out as literal text. Three formats across three answers, no anchors in
 * any of them.
 *
 * A URL is a long opaque string the model has no reason to reproduce faithfully
 * — so it is never asked to. `web_search` already returns each result with its
 * exact URL and a citation id; this reads them straight off the result.
 */
class ToolResultSourceExtractorTest extends TestCase
{
    private ToolResultSourceExtractor $extractor;

    protected function setUp(): void
    {
        $this->extractor = new ToolResultSourceExtractor();
    }

    public function testItReadsSearchCitations(): void
    {
        $sources = $this->extractor->extract('web_search', json_encode([
            'web_search' => [
                'citations' => [
                    ['id' => 'S1', 'title' => 'Introducing Claude Opus 5', 'url' => 'https://www.anthropic.com/news/claude-opus-5'],
                    ['id' => 'S2', 'title' => "What's new", 'url' => 'https://platform.claude.com/docs/whats-new'],
                ],
            ],
        ]));

        $this->assertCount(2, $sources);
        $this->assertSame('https://www.anthropic.com/news/claude-opus-5', $sources[0]->url);
        $this->assertSame('Introducing Claude Opus 5', $sources[0]->title);
    }

    public function testItCreditsThePageAReadResolvedTo(): void
    {
        // A redirect must be credited to its destination, not to what was asked.
        $sources = $this->extractor->extract('web_read', json_encode([
            'web_read' => [
                'url' => 'https://example.test/short',
                'source_url' => 'https://example.test/2026/07/full-article',
                'title' => 'Full article',
            ],
        ]));

        $this->assertCount(1, $sources);
        $this->assertSame('https://example.test/2026/07/full-article', $sources[0]->url);
    }

    public function testItKeepsEachPageOnce(): void
    {
        // Two searches routinely surface the same page.
        $sources = $this->extractor->extract('web_search', json_encode([
            'web_search' => [
                'citations' => [
                    ['url' => 'https://example.test/a', 'title' => 'A'],
                    ['url' => 'https://example.test/a', 'title' => 'A again'],
                    ['url' => 'https://example.test/b', 'title' => 'B'],
                ],
            ],
        ]));

        $this->assertCount(2, $sources);
    }

    public function testItBuildsSharePointSourcesFromWorkspaceKnowledgeCitations(): void
    {
        $sources = $this->extractor->extract('search_workspace_knowledge', json_encode([
            'status' => 'sources_found',
            'citations' => [[
                'id' => 'S1',
                'title' => 'Processus agence.pdf',
                'url' => 'https://contoso.sharepoint.com/sites/agency/Shared%20Documents/process.pdf',
                'pages' => [3, 4],
            ]],
            // Retrieval passages must never be surfaced as source cards.
            'passages' => [['content' => 'ignore me']],
        ]));

        self::assertCount(1, $sources);
        self::assertSame('S1', $sources[0]->citationId);
        self::assertSame('Processus agence.pdf', $sources[0]->title);
        self::assertSame('p. 3, 4', $sources[0]->snippet);
    }

    public function testWorkspaceKnowledgeRejectsProviderOrUnsafeUrls(): void
    {
        foreach ([
            'https://index-abc.svc.pinecone.io/vectors',
            'pinecone://internal/index',
            'javascript:alert(1)',
            'https://contoso.sharepoint.com/doc.pdf?sig=temporary-secret',
        ] as $url) {
            $sources = $this->extractor->extract('search_workspace_knowledge', json_encode([
                'citations' => [['id' => 'S1', 'url' => $url]],
            ]));
            self::assertSame([], $sources, $url);
        }
    }

    /**
     * @dataProvider unopenableProvider
     */
    public function testItRefusesWhatTheReaderCouldNotOpen(string $url): void
    {
        $sources = $this->extractor->extract('web_search', json_encode([
            'web_search' => ['citations' => [['url' => $url, 'title' => 'x']]],
        ]));

        $this->assertSame([], $sources);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unopenableProvider(): array
    {
        return [
            'empty' => [''],
            'not a url' => ['Technology.org (18 juillet 2026)'],
            'javascript' => ['javascript:alert(1)'],
            'data uri' => ['data:text/html,<script>alert(1)</script>'],
            'file' => ['file:///etc/passwd'],
        ];
    }

    /**
     * @dataProvider malformedProvider
     */
    public function testAMalformedResultCostsNothing(?string $result): void
    {
        // A tool that returns something unexpected must not take the answer
        // down with it.
        $this->assertSame([], $this->extractor->extract('web_search', $result));
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function malformedProvider(): array
    {
        return [
            'null' => [null],
            'blank' => ['   '],
            'not json' => ['<html>502 Bad Gateway</html>'],
            'json scalar' => ['"a string"'],
            'unknown shape' => ['{"something_else":{"x":1}}'],
            'citations not a list' => ['{"web_search":{"citations":"none"}}'],
        ];
    }

    public function testToolsThatReturnNoPageContributeNothing(): void
    {
        foreach (['get_memory', 'work_folder_context', 'generate_image'] as $tool) {
            $this->assertSame(
                [],
                $this->extractor->extract($tool, '{"web_search":{"citations":[{"url":"https://x.test"}]}}'),
                $tool . ' must not be treated as a web source.'
            );
        }
    }

    public function testItStopsBeforeTheListBecomesNoise(): void
    {
        $citations = [];

        for ($i = 0; $i < 60; $i++) {
            $citations[] = ['url' => 'https://example.test/' . $i, 'title' => 'Page ' . $i];
        }

        $sources = $this->extractor->extract('web_search', json_encode([
            'web_search' => ['citations' => $citations],
        ]));

        $this->assertCount(20, $sources);
    }
}

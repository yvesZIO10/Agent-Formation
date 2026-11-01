<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\StreamPartAssembler;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use PHPUnit\Framework\TestCase;

final class WorkspaceKnowledgeCitationGuardTest extends TestCase
{
    public function testAcceptsAnAnswerWhoseMarkerAndCardMatchTheToolResult(): void
    {
        $parts = new PartCollection([
            $this->knowledgeTool('call-1', 'https://tenant.sharepoint.com/sites/a/report.pdf'),
            new SourcePart('https://tenant.sharepoint.com/sites/a/report.pdf', 'Rapport', 'pages 2', 'D1'),
            new TextPart('Le budget est validé [D1].'),
        ]);

        $result = (new WorkspaceKnowledgeCitationGuard())->finalize($parts);

        self::assertTrue($result->valid);
        self::assertFalse($result->replacedWithSafeAbstention);
        self::assertSame('Le budget est validé [D1].', $result->parts->toPlainText());
    }

    public function testMissingCitationBecomesSafeAbstentionWithoutSourceCard(): void
    {
        $parts = new PartCollection([
            $this->knowledgeTool('call-1', 'https://tenant.sharepoint.com/sites/a/report.pdf'),
            new SourcePart('https://tenant.sharepoint.com/sites/a/report.pdf', 'Rapport', null, 'D1'),
            new TextPart('Le budget est validé.'),
        ]);

        $result = (new WorkspaceKnowledgeCitationGuard())->finalize($parts);

        self::assertFalse($result->valid);
        self::assertTrue($result->replacedWithSafeAbstention);
        self::assertSame('MISSING_CITATION', $result->reason);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $result->parts->toPlainText());
        self::assertCount(0, array_filter(
            $result->parts->all(),
            static fn (mixed $part): bool => $part instanceof SourcePart,
        ));
    }

    public function testUnknownMarkerAndInventedUrlAreRejected(): void
    {
        $guard = new WorkspaceKnowledgeCitationGuard();
        $base = [
            $this->knowledgeTool('call-1', 'https://tenant.sharepoint.com/sites/a/report.pdf'),
            new SourcePart('https://tenant.sharepoint.com/sites/a/report.pdf', 'Rapport', null, 'D1'),
        ];

        $unknown = $guard->finalize(new PartCollection([
            ...$base,
            new TextPart('Réponse [D2].'),
        ]));
        $invented = $guard->finalize(new PartCollection([
            ...$base,
            new TextPart('Réponse [D1] https://evil.example/faux'),
        ]));

        self::assertSame('UNKNOWN_CITATION_MARKER', $unknown->reason);
        self::assertSame('INVENTED_URL', $invented->reason);
    }

    public function testAbstentionCannotPersistCitationMarkersOrCards(): void
    {
        $tool = new ToolPart(
            'call-1',
            WorkspaceKnowledgeCitationGuard::TOOL,
            [],
            'result',
            json_encode(['status' => 'abstain', 'citations' => []], JSON_THROW_ON_ERROR),
        );

        $result = (new WorkspaceKnowledgeCitationGuard())->finalize(new PartCollection([
            $tool,
            new SourcePart('https://tenant.sharepoint.com/forbidden.pdf', 'Interdit', null, 'D1'),
            new TextPart('Je ne sais pas [D1].'),
        ]));

        self::assertSame('CITATION_AFTER_ABSTENTION', $result->reason);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $result->parts->toPlainText());
    }

    public function testAContainerCannotPersistAnExtraKnowledgeSourceCard(): void
    {
        $result = (new WorkspaceKnowledgeCitationGuard())->finalize(new PartCollection([
            $this->knowledgeTool('call-1', 'https://tenant.sharepoint.com/sites/a/report.pdf'),
            new SourcePart('https://tenant.sharepoint.com/sites/a/report.pdf', 'Rapport', null, 'D1'),
            new SourcePart('https://tenant.sharepoint.com/sites/a/secret.pdf', 'Secret', null, 'D2'),
            new TextPart('Le budget est validé [D1].'),
        ]));

        self::assertFalse($result->valid);
        self::assertSame('UNKNOWN_SOURCE_CARD', $result->reason);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $result->parts->toPlainText());
    }

    public function testDuplicateMarkerIsNotRenumberedAndIsRejectedWhenUrlsDiffer(): void
    {
        $assembler = new StreamPartAssembler();
        $parts = $assembler->fold(new PartCollection(), $this->toolStream(
            'call-1',
            'https://tenant.sharepoint.com/one.pdf',
        ));
        $parts = $assembler->fold($parts, $this->toolStream(
            'call-2',
            'https://tenant.sharepoint.com/two.pdf',
        ));
        $parts = $parts->append(new TextPart('Réponse [D1].'));

        $citations = array_values(array_filter(
            $parts->all(),
            static fn (mixed $part): bool => $part instanceof SourcePart,
        ));
        self::assertSame(['D1', 'D1'], array_map(
            static fn (SourcePart $part): ?string => $part->citationId,
            $citations,
        ));

        $result = (new WorkspaceKnowledgeCitationGuard())->finalize($parts);
        self::assertSame('AMBIGUOUS_CITATION_ID', $result->reason);
    }

    public function testGroupedMarkersAndAWebPageInTheSameAnswerAreKept(): void
    {
        $tool = new ToolPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], 'result', json_encode([
            'status' => 'sources_found',
            'citations' => [
                ['id' => 'D1', 'url' => 'https://tenant.sharepoint.com/a.pdf', 'title' => 'A', 'pages' => []],
                ['id' => 'D2', 'url' => 'https://tenant.sharepoint.com/b.pdf', 'title' => 'B', 'pages' => []],
            ],
        ], JSON_THROW_ON_ERROR));
        $text = 'Le délai est de 15 jours [D1, D2], et la loi dit pareil [S1].';

        $result = (new WorkspaceKnowledgeCitationGuard())->finalize(new PartCollection([
            $tool,
            new SourcePart('https://tenant.sharepoint.com/a.pdf', 'A', null, 'D1'),
            new SourcePart('https://tenant.sharepoint.com/b.pdf', 'B', null, 'D2'),
            // A web search page numbered like the documents used to be.
            new SourcePart('https://www.legifrance.gouv.fr/code', 'Code du travail', null, 'S1'),
            new TextPart($text),
        ]));

        self::assertTrue($result->valid);
        self::assertSame($text, $result->parts->toPlainText());
    }

    public function testNothingFoundInTheFolderOffersToSearchTheWholeWorkspace(): void
    {
        $tool = new ToolPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], 'result',
            json_encode(['status' => 'abstain', 'scope' => 'folder', 'citations' => []], JSON_THROW_ON_ERROR));

        $result = (new WorkspaceKnowledgeCitationGuard())->finalize(new PartCollection([
            $tool,
            new TextPart('Le budget est sans doute de 400 millions.'),
        ]));

        self::assertSame('NO_AUTHORIZED_SOURCE', $result->reason);
        self::assertSame(
            WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION . ' ' . WorkspaceKnowledgeCitationGuard::WIDEN_OFFER,
            $result->parts->toPlainText(),
        );
    }

    /** 04/10: eight reads of a project connection were replaced because « Dunia » was also searched in the documents. */
    public function testAnAnswerFromAnotherToolStandsWhenTheDocumentsHadNothing(): void
    {
        $knowledge = new ToolPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], 'result',
            json_encode(['status' => 'abstain', 'scope' => 'workspace', 'citations' => []], JSON_THROW_ON_ERROR));
        $connection = new ToolPart('call-2', 'mcp__agence_x__lire', [], 'result', '{"projects":[{"name":"Dunia"}]}');
        $guard = new WorkspaceKnowledgeCitationGuard();

        $kept = $guard->finalize(new PartCollection([$knowledge, $connection, new TextPart('Le projet Dunia est en montage.')]));
        self::assertTrue($kept->valid);
        self::assertSame('Le projet Dunia est en montage.', $kept->parts->toPlainText());

        // Citing a document that was never found is still refused.
        $cited = $guard->finalize(new PartCollection([$knowledge, $connection, new TextPart('Selon la procédure [D1].')]));
        self::assertSame('CITATION_AFTER_ABSTENTION', $cited->reason);

        // Documents found but not used: the connection's answer stands too (MISSING_CITATION on the VPS).
        $found = new ToolPart('call-3', WorkspaceKnowledgeCitationGuard::TOOL, [], 'result', json_encode([
            'status' => 'sources_found',
            'citations' => [['id' => 'D1', 'url' => 'https://tenant.sharepoint.com/dunia.pdf', 'title' => 'Dunia', 'pages' => [1]]],
        ], JSON_THROW_ON_ERROR));
        self::assertTrue($guard->finalize(new PartCollection([$found, $connection, new TextPart('Aucun projet Dunia dans L’Agence X.')]))->valid);
        // Without another source of facts (chat history is not one), an uncited answer is still replaced.
        self::assertSame('MISSING_CITATION', $guard->finalize(new PartCollection([$found, new TextPart('Le budget est de 400 millions.')]))->reason);
        $history = new ToolPart('call-4', 'chat_history', [], 'result', 'Recent chats…');
        self::assertSame('MISSING_CITATION', $guard->finalize(new PartCollection([$found, $history, new TextPart('Le budget est de 400 millions.')]))->reason);
    }

    public function testALinkQuotedByTheDocumentIsPassedOnButAnInventedOneIsNot(): void
    {
        // q19, 02/10: the procedure's own Google Forms link was refused as invented.
        $raw = json_encode([
            'status' => 'sources_found',
            'citations' => [['id' => 'D1', 'url' => 'https://tenant.sharepoint.com/test.pdf', 'title' => 'Test', 'pages' => [1]]],
            'passages' => [['citation_id' => 'D1', 'content' => 'Créer le questionnaire sur https://docs.google.com/forms/u/0/ avec le template.']],
        ], JSON_THROW_ON_ERROR);
        $parts = (new StreamPartAssembler())->fold(new PartCollection(), new ToolResultPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], $raw));
        $answer = static fn (string $text): PartCollection => $parts->append(new TextPart($text));
        $guard = new WorkspaceKnowledgeCitationGuard();

        self::assertTrue($guard->finalize($answer('Utilisez [Google Forms](https://docs.google.com/forms/u/0/) [D1].'))->valid);
        self::assertSame('INVENTED_URL', $guard->finalize($answer('Utilisez https://evil.example/forms [D1].'))->reason);
    }

    public function testAServiceFailureIsNotPresentedAsNoReliableSource(): void
    {
        $tool = new ToolPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], 'result',
            json_encode(['status' => 'abstain', 'reason' => 'KNOWLEDGE_UNAVAILABLE', 'citations' => []], JSON_THROW_ON_ERROR));

        $result = (new WorkspaceKnowledgeCitationGuard())->finalize(new PartCollection([$tool, new TextPart('Sans doute 15 jours.')]));

        self::assertSame('KNOWLEDGE_UNAVAILABLE', $result->reason);
        self::assertSame(WorkspaceKnowledgeCitationGuard::UNAVAILABLE, $result->parts->toPlainText());
    }

    public function testAssemblerNeverPersistsRawWorkspacePassages(): void
    {
        $raw = json_encode([
            'status' => 'sources_found',
            'passages' => [['content' => 'raw confidential passage']],
            'citations' => [[
                'id' => 'D1',
                'title' => 'Rapport',
                'url' => 'https://tenant.sharepoint.com/report.pdf',
                'pages' => [1],
            ]],
        ], JSON_THROW_ON_ERROR);
        $parts = (new StreamPartAssembler())->fold(
            new PartCollection(),
            new ToolResultPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], $raw),
        );

        $tool = array_values(array_filter(
            $parts->all(),
            static fn (mixed $part): bool => $part instanceof ToolPart,
        ))[0];
        self::assertInstanceOf(ToolPart::class, $tool);
        self::assertStringNotContainsString('raw confidential passage', (string) $tool->result);
        self::assertStringNotContainsString('passages', (string) $tool->result);
        self::assertStringContainsString('citations', (string) $tool->result);
    }

    private function knowledgeTool(string $id, string $url): ToolPart
    {
        return new ToolPart(
            $id,
            WorkspaceKnowledgeCitationGuard::TOOL,
            [],
            'result',
            $this->toolJson($url),
        );
    }

    private function toolStream(string $id, string $url): ToolResultPart
    {
        return new ToolResultPart(
            $id,
            WorkspaceKnowledgeCitationGuard::TOOL,
            [],
            $this->toolJson($url),
        );
    }

    private function toolJson(string $url): string
    {
        return json_encode([
            'status' => 'sources_found',
            'citations' => [[
                'id' => 'D1',
                'source_id' => 'opaque-1',
                'title' => 'Rapport',
                'url' => $url,
                'pages' => [2],
            ]],
        ], JSON_THROW_ON_ERROR);
    }
}

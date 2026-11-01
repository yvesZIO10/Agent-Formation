<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Application\Services\WorkspaceKnowledgeCitationScope;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ReasoningPart;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use PHPUnit\Framework\TestCase;

final class WorkspaceKnowledgeCitationSafetyTest extends TestCase
{
    public function testNoAuthorizedSourceReplacesUnmarkedHallucinationAndReasoning(): void
    {
        $parts = new PartCollection([
            $this->tool('{"status":"abstain","citations":[]}'),
            new ReasoningPart([], 'The guessed budget is confidential.'),
            new TextPart('Le budget du projet Lagon Aurora est de 400 millions.'),
        ]);
        $result = (new WorkspaceKnowledgeCitationGuard())->finalize($parts);
        self::assertSame('NO_AUTHORIZED_SOURCE', $result->reason);
        self::assertTrue($result->replacedWithSafeAbstention);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $result->parts->toPlainText());
        self::assertCount(0, array_filter($result->parts->all(), static fn ($part) => $part instanceof ReasoningPart));
    }

    /** @dataProvider malformedResults */
    public function testMalformedToolResultsNeverAuthorizeModelProse(?string $result): void
    {
        $guarded = (new WorkspaceKnowledgeCitationGuard())->finalize(new PartCollection([
            $this->tool($result),
            new SourcePart('https://tenant.sharepoint.com/a.pdf', 'A', null, 'D1'),
            new TextPart('The budget is approved [D1].'),
        ]));
        self::assertFalse($guarded->valid);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $guarded->parts->toPlainText());
        self::assertCount(0, array_filter($guarded->parts->all(), static fn ($part) => $part instanceof SourcePart));
    }

    public static function malformedResults(): array
    {
        return [
            'null' => [null], 'invalid JSON' => ['not JSON'], 'scalar' => ['true'],
            'missing status' => ['{"citations":[]}'],
            'unknown status' => ['{"status":"ok","citations":[]}'],
            'wrong citations type' => ['{"status":"sources_found","citations":"S1"}'],
            'empty sources' => ['{"status":"sources_found","citations":[]}'],
            'wrong id type' => ['{"status":"sources_found","citations":[{"id":[],"url":"https://tenant.sharepoint.com/a.pdf"}]}'],
            'wrong url type' => ['{"status":"sources_found","citations":[{"id":"D1","url":[]}]}'],
            'partly malformed' => ['{"status":"sources_found","citations":[{"id":"D1","url":"https://tenant.sharepoint.com/a.pdf"},false]}'],
            'abstain with source' => ['{"status":"abstain","citations":[{"id":"D1","url":"https://tenant.sharepoint.com/a.pdf"}]}'],
        ];
    }

    public function testConversationWithoutKnowledgeCallIsUnchangedEvenWhenInterrupted(): void
    {
        $parts = new PartCollection([new TextPart('Bonjour !')]);
        $guard = new WorkspaceKnowledgeCitationGuard();
        self::assertSame($parts, $guard->finalize($parts)->parts);
        self::assertSame($parts, $guard->interrupted($parts)->parts);
        self::assertFalse($guard->finalize($parts)->knowledgeUsed);
    }

    public function testValidatedKnowledgeAnswerStillRemovesUnvalidatedReasoning(): void
    {
        $result = (new WorkspaceKnowledgeCitationGuard())->finalize(new PartCollection([
            $this->tool('{"status":"sources_found","citations":[{"id":"D1","url":"https://tenant.sharepoint.com/a.pdf"}]}'),
            new ReasoningPart([], 'Unvalidated reasoning'),
            new SourcePart('https://tenant.sharepoint.com/a.pdf', 'A', null, 'D1'),
            new TextPart('The approved budget is documented [D1].'),
        ]));
        self::assertTrue($result->valid);
        self::assertSame('The approved budget is documented [D1].', $result->parts->toPlainText());
        self::assertCount(0, array_filter($result->parts->all(), static fn ($part) => $part instanceof ReasoningPart));
        self::assertCount(1, array_filter($result->parts->all(), static fn ($part) => $part instanceof SourcePart));
    }

    public function testPendingAndInterruptedKnowledgeCallCannotExposeProseOrReasoning(): void
    {
        $parts = new PartCollection([
            new ToolPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], 'call'),
            new ReasoningPart([], 'Unvalidated reasoning'),
            new TextPart('Unvalidated claim'),
            new SourcePart('https://tenant.sharepoint.com/a.pdf', 'A', null, 'D1'),
        ]);
        $guard = new WorkspaceKnowledgeCitationGuard();
        self::assertCount(1, $guard->pendingSnapshot($parts)->all());
        self::assertInstanceOf(ToolPart::class, $guard->pendingSnapshot($parts)->all()[0]);
        self::assertSame('KNOWLEDGE_STREAM_INTERRUPTED', $guard->interrupted($parts)->reason);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $guard->interrupted($parts)->parts->toPlainText());
        self::assertFalse($guard->finalize($parts)->valid);
    }

    public function testScopeReusesUrlsAcrossRoundsAndDoesNotConsumeIdsForInvalidResult(): void
    {
        $scope = new WorkspaceKnowledgeCitationScope();
        self::assertSame('D1', $this->normalize($scope, 'a')['citations'][0]['id']);
        $invalid = json_decode($scope->normalize(WorkspaceKnowledgeCitationGuard::TOOL, json_encode([
            'status' => 'sources_found',
            'citations' => [['id' => 'D1', 'url' => 'https://tenant.sharepoint.com/rejected.pdf']],
            'passages' => [['citation_id' => 'D2', 'content' => 'invalid mapping']],
        ], JSON_THROW_ON_ERROR)), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('abstain', $invalid['status']);
        self::assertSame('D2', $this->normalize($scope, 'b')['citations'][0]['id']);
        self::assertSame('D1', $this->normalize($scope, 'a')['passages'][0]['citation_id']);
        self::assertSame('D1', $this->normalize(new WorkspaceKnowledgeCitationScope(), 'b')['citations'][0]['id']);
        self::assertSame('arbitrary JSON', $scope->normalize('another_tool', 'arbitrary JSON'));
    }

    public function testMalformedScopeNeverSendsPassagesOrAmbiguousIdsToModel(): void
    {
        $scope = new WorkspaceKnowledgeCitationScope();
        foreach ([
            'not JSON',
            '{"status":"abstain","citations":[],"passages":[{"content":"must not leak"}]}',
            '{"status":"sources_found","citations":[],"passages":[]}',
            '{"status":"sources_found","citations":[{"id":"D1","url":"https://tenant.sharepoint.com/a.pdf"},{"id":"D1","url":"https://tenant.sharepoint.com/b.pdf"}],"passages":[{"citation_id":"S1","content":"must not leak"}]}',
        ] as $raw) {
            $safe = json_decode($scope->normalize(WorkspaceKnowledgeCitationGuard::TOOL, $raw), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('abstain', $safe['status']);
            self::assertSame([], $safe['citations']);
            self::assertSame([], $safe['passages']);
        }
    }

    private function normalize(WorkspaceKnowledgeCitationScope $scope, string $name): array
    {
        return json_decode($scope->normalize(WorkspaceKnowledgeCitationGuard::TOOL, json_encode([
            'status' => 'sources_found',
            'citations' => [['id' => 'D1', 'url' => 'https://tenant.sharepoint.com/' . $name . '.pdf']],
            'passages' => [['citation_id' => 'D1', 'content' => 'Source text']],
        ], JSON_THROW_ON_ERROR)), true, 512, JSON_THROW_ON_ERROR);
    }

    private function tool(?string $result): ToolPart
    {
        return new ToolPart('call-1', WorkspaceKnowledgeCitationGuard::TOOL, [], 'result', $result);
    }
}

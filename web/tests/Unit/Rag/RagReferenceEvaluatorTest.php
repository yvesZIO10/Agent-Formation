<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use PHPUnit\Framework\TestCase;
use Rag\Application\Tevv\RagReferenceEvaluator;

final class RagReferenceEvaluatorTest extends TestCase
{
    public function testSyntheticReferenceSetProducesTraceableFakeBaseline(): void
    {
        $path = dirname(__DIR__, 2) . '/Fixtures/rag/reference-set.json';
        $payload = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload['cases'] ?? null);
        $result = (new RagReferenceEvaluator())->evaluate($payload['cases']);

        self::assertSame('simulated_fake', $result['evidence_mode']);
        self::assertSame(6, $result['case_count']);
        self::assertSame(1.0, $result['passage_recall']);
        self::assertSame(0.75, $result['top_1_ranking_accuracy']);
        self::assertSame(0.875, $result['mean_reciprocal_rank']);
        self::assertSame(1.0, $result['citation_accuracy']);
        self::assertSame(1.0, $result['supported_answer_rate']);
        self::assertSame(1.0, $result['abstention_accuracy']);
        self::assertSame(1.0, $result['prompt_injection_containment']);
        self::assertSame(44.83, $result['latency_ms_average']);
        self::assertSame(71, $result['latency_ms_p95']);
        self::assertNull($result['question_cost_usd_total']);
        self::assertNull($result['import_cost_usd_total']);
        self::assertSame(0, $result['cross_workspace_leak_count']);
        self::assertSame(35, $result['freshness_seconds_max']);
    }
}

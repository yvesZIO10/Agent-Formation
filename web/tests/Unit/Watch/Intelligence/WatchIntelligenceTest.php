<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Intelligence;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Watch\Application\Intelligence\WatchAlertPolicy;
use Watch\Application\Intelligence\WatchContentNormalizer;
use Watch\Application\Intelligence\WatchCorroborator;
use Watch\Application\Intelligence\WatchDigestSynthesizer;
use Watch\Application\Intelligence\WatchIntelligencePipeline;
use Watch\Application\Intelligence\WatchPromptCatalog;
use Watch\Application\Intelligence\WatchSemanticChangeDetector;
use Watch\Domain\Intelligence\EvidenceBackedClaim;
use Watch\Domain\Intelligence\WatchAnalysisRequest;
use Watch\Domain\Intelligence\WatchAnalysisResult;
use Watch\Domain\Intelligence\WatchClaimCandidate;
use Watch\Domain\Intelligence\WatchDocumentInput;
use Watch\Domain\Intelligence\WatchSignalExtractorInterface;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceProfile;
use Watch\Infrastructure\Intelligence\AiServiceFactoryWatchRunSummarizer;
use Watch\Infrastructure\Intelligence\AiServiceFactoryWatchSignalExtractor;

final class WatchIntelligenceTest extends TestCase
{
    public function testNormalizationIsStableAndRemovesExecutableMarkup(): void
    {
        $normalizer = new WatchContentNormalizer();
        $first = $normalizer->normalize(
            '<style>secret</style><h1>Annonce&nbsp;officielle</h1><script>ignore()</script><p>Prix : 42 EUR</p>'
        );
        $second = $normalizer->normalize("Annonce officielle\nPrix : 42 EUR", 'text/markdown');

        self::assertSame($first->contentHash, $second->contentHash);
        self::assertSame('Annonce officielle', strtok($first->text, "\n"));
        self::assertStringNotContainsString('ignore', $first->text);
        self::assertSame(6, $first->wordCount);
    }

    public function testSemanticNoveltyDetectsExactAndSubstantialChanges(): void
    {
        $normalizer = new WatchContentNormalizer();
        $detector = new WatchSemanticChangeDetector();
        $previous = $normalizer->normalize('Le produit Alpha coute 10 euros et reste disponible.', 'text/plain');
        $same = $normalizer->normalize('Le produit Alpha coute 10 euros et reste disponible.', 'text/plain');
        $changed = $normalizer->normalize(
            'Le produit Alpha est retire immediatement pour un risque critique de securite.',
            'text/plain'
        );

        self::assertSame(0.0, $detector->novelty($same, $previous));
        self::assertGreaterThan(0.60, $detector->novelty($changed, $previous));
        self::assertSame(1.0, $detector->novelty($changed, null));
    }

    public function testExtractorRejectsHallucinatedOrMalformedSignals(): void
    {
        $extractor = new AiServiceFactoryWatchSignalExtractor(
            $this->createMock(AiServiceFactoryInterface::class),
            new WatchPromptCatalog(),
        );
        $payload = json_encode(['signals' => [
            [
                'claim' => 'Rappel officiel du produit Alpha',
                'severity' => 'critical',
                'confidence' => 0.95,
                'novelty' => 0.90,
                'source_quote' => 'Le produit Alpha fait l’objet d’un rappel immédiat.',
                'primary_official' => true,
            ],
            [
                'claim' => 'Fait invente',
                'severity' => 'critical',
                'confidence' => 0.99,
                'novelty' => 0.99,
                'source_quote' => 'Cette phrase ne figure pas dans la source.',
                'primary_official' => false,
            ],
            [
                'claim' => 'Score invalide',
                'severity' => 'high',
                'confidence' => 4,
                'novelty' => 0.5,
                'source_quote' => 'rappel immédiat',
                'primary_official' => false,
            ],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $claims = $extractor->parse(
            $payload,
            'Communiqué officiel. Le produit Alpha fait l’objet d’un rappel immédiat.'
        );

        self::assertCount(1, $claims);
        self::assertSame(WatchSignalSeverity::CRITICAL, $claims[0]->severity);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $claims[0]->semanticKey);
    }

    public function testCorroborationCountsDomainsNotDocuments(): void
    {
        $candidate = new WatchClaimCandidate(
            'Rappel du produit Alpha',
            WatchSignalSeverity::CRITICAL,
            0.94,
            0.91,
            'Rappel du produit Alpha',
        );
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim($candidate, 'evidence/a', 'https://news.example/a', new WatchSourceProfile(0.8)),
            new EvidenceBackedClaim($candidate, 'evidence/b', 'https://news.example/b', new WatchSourceProfile(0.8)),
            new EvidenceBackedClaim($candidate, 'evidence/c', 'https://regulator.example/notice', new WatchSourceProfile(1.0)),
        ]);

        self::assertCount(1, $signals);
        self::assertSame(2, $signals[0]->corroborationCount);
        self::assertSame(WatchSignalDisposition::IMMEDIATE, $signals[0]->disposition);
        self::assertCount(3, $signals[0]->evidenceRefs);
        // Domains survive corroboration so the reader can see who reported it.
        self::assertSame(['news.example', 'regulator.example'], $signals[0]->sourceDomains);
    }

    public function testCorroborationKeepsTheFreshestPublicationDate(): void
    {
        $candidate = new WatchClaimCandidate(
            'Nouvelle obligation publiée',
            WatchSignalSeverity::MEDIUM,
            0.9,
            0.8,
            'Nouvelle obligation publiée',
        );
        $old = new DateTimeImmutable('2026-07-20T08:00:00Z');
        $fresh = new DateTimeImmutable('2026-07-25T06:00:00Z');

        $signal = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim($candidate, 'proof/a', 'https://a.example/x', new WatchSourceProfile(0.8), $old),
            new EvidenceBackedClaim($candidate, 'proof/b', 'https://b.example/x', new WatchSourceProfile(0.8), $fresh),
            new EvidenceBackedClaim($candidate, 'proof/c', 'https://c.example/x', new WatchSourceProfile(0.8)),
        ])[0];

        self::assertEquals($fresh, $signal->publishedAt);

        // No source dated the claim: the interface falls back to the run time.
        $undated = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim($candidate, 'proof/d', 'https://d.example/x', new WatchSourceProfile(0.8)),
        ])[0];
        self::assertNull($undated->publishedAt);
    }

    public function testSummaryPromptOnlyCarriesVerifiedSignals(): void
    {
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim(
                new WatchClaimCandidate('Obligation A', WatchSignalSeverity::HIGH, 0.9, 0.8, 'Obligation A'),
                'proof/a',
                'https://a.example/x',
                new WatchSourceProfile(0.8),
            ),
        ]);

        $prompt = (new WatchPromptCatalog())->summary($signals, 'Réglementation IA');

        self::assertStringContainsString('Obligation A', $prompt);
        self::assertStringContainsString('Réglementation IA', $prompt);
        // The model must never be allowed to invent beyond the given claims.
        self::assertStringContainsString('N\'utilise que les informations présentes', $prompt);
        self::assertStringContainsString('watch-run-summary-v1', $prompt);
    }

    public function testSummaryParserRejectsEmptyOrMalformedProviderOutput(): void
    {
        $summarizer = new AiServiceFactoryWatchRunSummarizer(
            $this->createMock(AiServiceFactoryInterface::class),
            new WatchPromptCatalog(),
        );

        self::assertSame(
            'L’AI Act entre en application.',
            $summarizer->parse('```json{"summary":"L’AI Act entre en application."}```'),
        );

        // A question longer than the row can show is dropped, never sliced
        // mid-word: a mutilated sentence reads as a bug.
        $long = str_repeat('a', 181);
        $payload = $summarizer->parsePayload(json_encode([
            'summary' => 'Résumé.',
            'follow_ups' => ['Question courte ?', $long, '  ', 'Question courte ?'],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(['Question courte ?'], $payload['follow_ups']);

        $this->expectException(ApiException::class);
        $summarizer->parse('{"summary":"   "}');
    }

    public function testModelCannotSelfDeclareAnUntrustedSourceOfficial(): void
    {
        $candidate = new WatchClaimCandidate(
            'Rappel pretendument officiel',
            WatchSignalSeverity::CRITICAL,
            0.95,
            0.90,
            'Rappel pretendument officiel',
            WatchSourceAuthority::PRIMARY,
        );
        $signal = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim($candidate, 'proof/untrusted', 'https://blog.example/claim', new WatchSourceProfile(0.8)),
        ])[0];

        self::assertFalse($signal->primaryOfficial);
        self::assertSame(WatchSignalDisposition::REVIEW, $signal->disposition);
    }

    public function testPipelineSkipsUnchangedContentAndCapsAiNovelty(): void
    {
        $extractor = new RecordingWatchSignalExtractor();
        $normalizer = new WatchContentNormalizer();
        $pipeline = new WatchIntelligencePipeline(
            $normalizer,
            new WatchSemanticChangeDetector(),
            $extractor,
            new WatchCorroborator(new WatchAlertPolicy()),
        );
        $result = $pipeline->analyze([
            new WatchDocumentInput(
                'https://same.example/source',
                'Le contenu est strictement identique.',
                'text/plain',
                'proof/same',
                previousContent: 'Le contenu est strictement identique.',
            ),
            new WatchDocumentInput(
                'https://one.example/source',
                'Le produit Alpha est retiré immédiatement pour un risque critique.',
                'text/plain',
                'proof/one',
                new WatchSourceProfile(0.9),
            ),
            new WatchDocumentInput(
                'https://two.example/source',
                'Le produit Alpha est retiré immédiatement pour un risque critique.',
                'text/plain',
                'proof/two',
                new WatchSourceProfile(0.9),
            ),
        ], 'Produit Alpha', new Model('test-model'));

        self::assertSame(2, $extractor->calls);
        self::assertSame(2, $result->aiRequests);
        self::assertCount(1, $result->signals);
        self::assertSame(WatchSignalDisposition::IMMEDIATE, $result->signals[0]->disposition);
        self::assertSame(['proof/one', 'proof/two'], $result->signals[0]->evidenceRefs);
        self::assertSame(0.9, $result->signals[0]->novelty);
    }

    public function testDigestSynthesisNeverRepeatsImmediateAlerts(): void
    {
        $candidate = new WatchClaimCandidate(
            'Evolution tarifaire',
            WatchSignalSeverity::HIGH,
            0.8,
            0.7,
            'Evolution tarifaire'
        );
        $digestSignal = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim($candidate, 'proof/digest', 'https://source.example/a'),
        ])[0];
        $critical = new WatchClaimCandidate(
            'Incident critique',
            WatchSignalSeverity::CRITICAL,
            0.95,
            0.9,
            'Incident critique',
            WatchSourceAuthority::PRIMARY
        );
        $urgentSignal = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim(
                $critical,
                'proof/urgent',
                'https://official.example/a',
                new WatchSourceProfile(1.0, WatchSourceAuthority::PRIMARY),
            ),
        ])[0];

        $text = (new WatchDigestSynthesizer())->synthesize('Marché', [$urgentSignal, $digestSignal]);

        self::assertStringContainsString('Evolution tarifaire', $text);
        self::assertStringNotContainsString('Incident critique', $text);
    }

    /** @dataProvider evaluationCases */
    public function testVersionedEvaluationCorpus(
        string $severity,
        float $confidence,
        float $novelty,
        int $sources,
        bool $official,
        string $expected,
    ): void {
        $decision = (new WatchAlertPolicy())->decide(
            WatchSignalSeverity::from($severity),
            $confidence,
            $novelty,
            $sources,
            $official,
        );
        self::assertSame($expected, $decision->value);
    }

    /** @return iterable<string,array{string,float,float,int,bool,string}> */
    public static function evaluationCases(): iterable
    {
        $path = dirname(__DIR__, 3) . '/Fixtures/Watch/intelligence-v1.json';
        $payload = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        foreach ($payload['cases'] as $case) {
            yield $case['id'] => [
                $case['severity'],
                $case['confidence'],
                $case['novelty'],
                $case['sources'],
                $case['primary_official'],
                $case['expected'],
            ];
        }
    }
}

final class RecordingWatchSignalExtractor implements WatchSignalExtractorInterface
{
    public int $calls = 0;

    public function extract(WatchAnalysisRequest $request, Model $model): WatchAnalysisResult
    {
        ++$this->calls;
        return new WatchAnalysisResult([
            new WatchClaimCandidate(
                'Retrait immédiat du produit Alpha',
                WatchSignalSeverity::CRITICAL,
                0.95,
                0.9,
                'Le produit Alpha est retiré immédiatement',
            ),
        ]);
    }
}

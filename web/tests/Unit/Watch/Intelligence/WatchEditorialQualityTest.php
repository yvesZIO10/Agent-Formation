<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Intelligence;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Watch\Application\Intelligence\WatchAlertPolicy;
use Watch\Application\Intelligence\WatchContentNormalizer;
use Watch\Application\Intelligence\WatchCorroborator;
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
use Watch\Domain\ValueObjects\WatchSignalType;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceProfile;
use Watch\Infrastructure\Intelligence\AiServiceFactoryWatchSignalEditor;
use Watch\Infrastructure\Intelligence\AiServiceFactoryWatchSignalExtractor;

/**
 * A watch exists to report what changed and to make it readable. These tests
 * hold both ends of that promise: encyclopaedia entries never reach the reader,
 * and what does reach them carries the material an article needs.
 */
final class WatchEditorialQualityTest extends TestCase
{
    private const SOURCE = 'Bruxelles impose l’étiquetage des contenus générés par IA à compter du 2 août 2026. '
        . 'L’ASI désigne une intelligence artificielle supérieure à l’humain dans tous les domaines.';

    public function testBackgroundMaterialIsScoredAsNotNewAndNeverReachesTheReader(): void
    {
        $extractor = $this->extractor();
        $payload = json_encode(['signals' => [
            [
                'claim' => 'L’ASI désigne une IA supérieure à l’humain.',
                'signal_type' => 'background',
                'severity' => 'info',
                // The model is confident and calls it brand new. It is neither:
                // it is a definition, and the reader wants none of it.
                'confidence' => 0.99,
                'novelty' => 0.95,
                'source_quote' => 'L’ASI désigne une intelligence artificielle supérieure à l’humain',
                'primary_official' => false,
            ],
        ]], JSON_THROW_ON_ERROR);

        $claims = $extractor->parse($payload, self::SOURCE);

        self::assertCount(1, $claims);
        self::assertSame(WatchSignalType::BACKGROUND, $claims[0]->type);
        self::assertSame(0.0, $claims[0]->novelty);

        // Zeroed novelty means the watch's own threshold rejects it, rather
        // than a second filter that could drift from the one operators tune.
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim($claims[0], 'proof/definition', 'https://example.test/lexique'),
        ]);
        self::assertSame(WatchSignalDisposition::DISMISSED, $signals[0]->disposition);
    }

    public function testAnActualChangeKeepsItsNoveltyAndCarriesTheMaterialAnArticleNeeds(): void
    {
        $payload = json_encode(['signals' => [
            [
                'claim' => 'L’étiquetage des contenus générés par IA devient obligatoire.',
                'signal_type' => 'decision',
                'event_date' => '2026-08-02',
                'severity' => 'high',
                'confidence' => 0.95,
                'novelty' => 0.90,
                'source_quote' => 'Bruxelles impose l’étiquetage des contenus générés par IA',
                'primary_official' => true,
            ],
        ]], JSON_THROW_ON_ERROR);

        $claims = $this->extractor()->parse($payload, self::SOURCE);

        self::assertSame(0.90, $claims[0]->novelty);
        self::assertSame(WatchSignalType::DECISION, $claims[0]->type);
        self::assertSame('2026-08-02', $claims[0]->eventDate?->format('Y-m-d'));

        // Corroboration used to drop the quote and the URL, which left nothing
        // factual for an article to be written from.
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim(
                $claims[0],
                'proof/regulation',
                'https://eur-lex.example/ai-act',
                source: new WatchSourceProfile(authority: WatchSourceAuthority::PRIMARY),
            ),
        ]);

        self::assertSame('Bruxelles impose l’étiquetage des contenus générés par IA', $signals[0]->sourceQuote);
        self::assertSame(['https://eur-lex.example/ai-act'], $signals[0]->sourceUrls);
        self::assertSame(WatchSignalType::DECISION, $signals[0]->type);
        self::assertSame('2026-08-02', $signals[0]->eventDate?->format('Y-m-d'));
        $factory = $this->createMock(\Ai\Domain\Services\AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $article = (new AiServiceFactoryWatchSignalEditor($factory, new WatchPromptCatalog()))
            ->editorialize($signals[0], 'IA', null, new Model('test-model'));
        self::assertSame($signals[0]->claim, $article->headline);
        self::assertSame('', $article->analysis, 'A short headline is not evidence for a long interpretation.');
        self::assertSame(0.0, $article->credits);
    }

    /**
     * The pipeline re-wraps every candidate to ground the model's novelty in
     * the measured change. That re-wrap once dropped the nature and the date,
     * which disarmed the background filter without any error surfacing: every
     * signal came back as an announcement with no date at all.
     */
    public function testGroundingNoveltyNeverLosesTheNatureOrTheDateOfTheChange(): void
    {
        $candidate = new WatchClaimCandidate(
            'L’ASI désigne une IA supérieure à l’humain.',
            WatchSignalSeverity::INFO,
            0.99,
            0.95,
            'L’ASI désigne une intelligence artificielle supérieure à l’humain',
            WatchSourceAuthority::STANDARD,
            WatchSignalType::BACKGROUND,
            new DateTimeImmutable('2024-07-12'),
        );

        $pipeline = new WatchIntelligencePipeline(
            new WatchContentNormalizer(),
            new WatchSemanticChangeDetector(),
            new class ($candidate) implements WatchSignalExtractorInterface {
                public function __construct(private WatchClaimCandidate $candidate)
                {
                }

                public function extract(WatchAnalysisRequest $request, Model $model): WatchAnalysisResult
                {
                    return new WatchAnalysisResult([$this->candidate]);
                }
            },
            new WatchCorroborator(new WatchAlertPolicy()),
        );

        $result = $pipeline->analyze(
            [new WatchDocumentInput(
                'https://example.test/lexique',
                'L’ASI désigne une intelligence artificielle supérieure à l’humain dans tous les domaines.',
                'text/plain',
                'proof/definition',
            )],
            'Réglementation IA',
            $this->createMock(Model::class),
        );

        $signal = $result->signals[0];
        self::assertSame(WatchSignalType::BACKGROUND, $signal->type);
        self::assertSame('2024-07-12', $signal->eventDate?->format('Y-m-d'));
        // And because the nature survived, the definition is filtered out.
        self::assertSame(WatchSignalDisposition::DISMISSED, $signal->disposition);
    }

    /**
     * Two outlets restating one event produced two signals in a real run, so
     * two full articles: the reader paid twice to read the same news.
     */
    public function testTwoWordingsOfTheSameEventBecomeOneCorroboratedSignal(): void
    {
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            $this->claim(
                'Le règlement européen sur l’IA entre en vigueur le 1er août 2024.',
                'https://www.centre-inffo.fr/ia',
            ),
            $this->claim(
                'Le règlement européen sur l’intelligence artificielle est entré en vigueur.',
                'https://www.entreprises.gouv.fr/ia',
            ),
        ]);

        self::assertCount(1, $signals);
        // And the merge makes the corroboration count honest rather than
        // showing "1 source" twice over.
        self::assertSame(2, $signals[0]->corroborationCount);
        self::assertCount(2, $signals[0]->sourceUrls);
    }

    /**
     * The deliberate limit of a lexical rule. These two claims report the same
     * provision of the AI Act, but share only "European Union" and "officially"
     * — boilerplate that recurs in every claim of this watch. Merging on that
     * evidence would fold genuinely different news together, which costs the
     * reader far more than one duplicate. Telling these apart needs meaning,
     * not vocabulary.
     */
    public function testASynonymousRestatementSharingNoDistinctiveWordsStaysSeparate(): void
    {
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            $this->claim(
                'L’Union européenne interdit officiellement certaines pratiques liées à l’IA.',
                'https://www.avocats-mathias.com/ia',
            ),
            $this->claim(
                'L’Union européenne bannit officiellement les systèmes d’IA à risque inacceptable.',
                'https://www.entreprises.gouv.fr/ia',
            ),
        ]);

        self::assertCount(2, $signals);
    }

    public function testNearbyButDistinctEventsAreNotFoldedTogether(): void
    {
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            $this->claim(
                'Le règlement européen sur l’IA a été publié au Journal officiel le 12 juillet 2024.',
                'https://www.centre-inffo.fr/ia',
            ),
            $this->claim(
                'La France débloque 400 millions d’euros pour neuf pôles d’innovation en IA.',
                'https://www.entreprises.gouv.fr/clusters',
            ),
        ]);

        self::assertCount(2, $signals);
    }

    public function testABarePairOfBoilerplateWordsIsNotEnoughToMerge(): void
    {
        // Both mention the European Union and its regulation, and nothing else
        // in common. Merging on that alone would hide real news.
        $signals = (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            $this->claim(
                'L’Union européenne ouvre une consultation sur les modèles génératifs.',
                'https://example.test/a',
            ),
            $this->claim(
                'L’Union européenne sanctionne un fournisseur de reconnaissance faciale.',
                'https://example.test/b',
            ),
        ]);

        self::assertCount(2, $signals);
    }

    /**
     * A citation card is read to decide whether a source is worth opening. The
     * excerpt used to be the opening 500 characters of the stripped page, which
     * is its menu.
     */
    public function testTheExcerptIsTheLeadOfThePageNotItsNavigation(): void
    {
        $page = "Intelligence artificielle\nNumérique\nAccueil\nDécryptages\n"
            . "Intelligence artificielle en France : un écosystème d’excellence\n"
            . "Le gouvernement français a sélectionné 28 entreprises et organisations pour "
            . "bénéficier d’un soutien dans le cadre de l’appel à projets Pionniers de l’IA.\n"
            . 'Partager cet article';

        $excerpt = (new WatchContentNormalizer())->normalize($page, 'text/plain')->excerpt;

        self::assertStringStartsWith('Le gouvernement français a sélectionné 28 entreprises', $excerpt);
        self::assertStringNotContainsString('Accueil', $excerpt);
        self::assertStringNotContainsString('Décryptages', $excerpt);
    }

    public function testConsentBannersAreNotMistakenForTheLead(): void
    {
        $page = "En poursuivant votre navigation sur ce site, vous acceptez les cookies "
            . "nécessaires à son bon fonctionnement et à la mesure d’audience.\n"
            . 'La Commission européenne a proposé de décaler l’entrée en application de '
            . 'certaines obligations de la loi sur l’intelligence artificielle.';

        $excerpt = (new WatchContentNormalizer())->normalize($page, 'text/plain')->excerpt;

        self::assertStringStartsWith('La Commission européenne', $excerpt);
    }

    public function testAPageWithNoProseShowsNoLeadRatherThanItsChrome(): void
    {
        // A video page: skip links and player controls, no sentence anywhere.
        $noProse = "Skip to player\nSkip to main content\nDailymotion Video Player\nSpeed 2x";
        self::assertSame('', (new WatchContentNormalizer())->normalize($noProse, 'text/plain')->excerpt);

        $long = str_repeat('mot ', 200) . 'fin.';
        $excerpt = (new WatchContentNormalizer())->normalize($long, 'text/plain')->excerpt;
        self::assertLessThanOrEqual(401, mb_strlen($excerpt));
        self::assertStringEndsWith('…', $excerpt);
        self::assertStringNotContainsString('mo…', $excerpt);
    }

    /**
     * Wordings and lengths taken from a real corpus: a bot wall in Hungarian,
     * a 404 page and a video page were all being kept as sources, and one of
     * them produced signals.
     */
    public function testAPageTooThinToSubstantiateAnythingIsNotASource(): void
    {
        $normalizer = new WatchContentNormalizer();

        $botWall = 'A fájlhoz vagy könyvtárhoz való hozzáférés automatizált programok számára nem '
            . 'engedélyezett. Kérjük, próbálja meg később, vagy vegye fel a kapcsolatot az '
            . 'üzemeltetővel. ' . str_repeat('szöveg ', 50);
        $notFound = 'We couldn’t find what you were looking for. This error has been logged. '
            . str_repeat('page ', 90);

        self::assertFalse($normalizer->normalize($botWall, 'text/plain')->substantiatesAClaim());
        self::assertFalse($normalizer->normalize($notFound, 'text/plain')->substantiatesAClaim());
        self::assertFalse($normalizer->normalize('Skip to player Speed 2x', 'text/plain')->substantiatesAClaim());

        // The thinnest genuine article of that corpus held 754 words.
        $article = 'La Commission européenne a proposé de décaler l’entrée en application. '
            . str_repeat('mot ', 750);
        self::assertTrue($normalizer->normalize($article, 'text/plain')->substantiatesAClaim());
    }

    /**
     * The rule must not become a vocabulary blocklist: a watch on artificial
     * intelligence legitimately publishes long articles about bots, robots and
     * captchas, and a block page can be written in any language.
     */
    public function testALongArticleAboutBotsRemainsASource(): void
    {
        $aboutBots = 'Les robots conversationnels et les captchas sont au cœur du débat sur '
            . 'la détection des bots. Accès refusé, vérification humaine : ces mécanismes '
            . 'se généralisent. ' . str_repeat('analyse ', 400);

        self::assertTrue(
            (new WatchContentNormalizer())->normalize($aboutBots, 'text/plain')->substantiatesAClaim(),
        );
    }

    private function claim(string $text, string $url): EvidenceBackedClaim
    {
        return new EvidenceBackedClaim(
            new WatchClaimCandidate($text, WatchSignalSeverity::HIGH, 0.95, 0.9, mb_substr($text, 0, 60)),
            'proof/' . md5($url),
            $url,
        );
    }

    public function testTheArticlePromptHandsOverTheObjectiveAndOnlyVerifiedMaterial(): void
    {
        $signal = $this->corroborated();
        $prompt = (new WatchPromptCatalog())->article(
            $signal,
            'Réglementation IA',
            'Je conseille des PME industrielles.',
        );

        self::assertStringContainsString('Je conseille des PME industrielles.', $prompt);
        self::assertStringContainsString($signal->claim, $prompt);
        self::assertStringContainsString($signal->sourceQuote, $prompt);
        self::assertStringContainsString('https://eur-lex.example/ai-act', $prompt);
        self::assertStringContainsString('2026-08-02', $prompt);
        // The reader is told the objective is missing rather than the model
        // inventing a situation for them.
        $anonymous = (new WatchPromptCatalog())->article($signal, 'Réglementation IA', null);
        self::assertStringContainsString('Non précisé.', $anonymous);
    }

    public function testAnArticleMissingItsReadingIsRefusedRatherThanPublishedHalfWritten(): void
    {
        $editor = $this->editor();

        $this->expectException(ApiException::class);
        $editor->parsePayload(json_encode([
            'headline' => 'Bruxelles impose l’étiquetage',
            'summary' => 'Les contenus générés par IA devront être signalés.',
            'analysis' => '',
            'takeaways' => ['Un point'],
            'so_what' => 'Anticipez.',
        ], JSON_THROW_ON_ERROR));
    }

    public function testAnArticleIsBoundedAndItsFillerTakeawaysDropped(): void
    {
        $article = $this->editor()->parsePayload(json_encode([
            'headline' => 'Bruxelles impose l’étiquetage des contenus générés par IA',
            'summary' => 'Les contenus générés par IA devront être signalés dès août 2026.',
            'analysis' => "Le texte ferme une zone grise.\n\nIl s'applique à tous les diffuseurs.",
            // An over-long entry is dropped, never cut: a sentence sliced
            // mid-word reads as a bug.
            'takeaways' => ['Anticiper la mise en conformité', str_repeat('a', 240), 'Anticiper la mise en conformité'],
            'so_what' => 'Vos clients industriels devront revoir leurs supports marketing.',
        ], JSON_THROW_ON_ERROR));

        self::assertSame(['Anticiper la mise en conformité'], $article['takeaways']);
        self::assertStringContainsString('zone grise', $article['analysis']);
        self::assertSame('Vos clients industriels devront revoir leurs supports marketing.', $article['so_what']);
    }

    private function corroborated(): \Watch\Domain\Intelligence\CorroboratedWatchSignal
    {
        $candidate = new WatchClaimCandidate(
            'L’étiquetage des contenus générés par IA devient obligatoire.',
            WatchSignalSeverity::HIGH,
            0.95,
            0.90,
            'Bruxelles impose l’étiquetage des contenus générés par IA',
            WatchSourceAuthority::PRIMARY,
            WatchSignalType::DECISION,
            new DateTimeImmutable('2026-08-02'),
        );

        return (new WatchCorroborator(new WatchAlertPolicy()))->corroborate([
            new EvidenceBackedClaim(
                $candidate,
                'proof/regulation',
                'https://eur-lex.example/ai-act',
                source: new WatchSourceProfile(authority: WatchSourceAuthority::PRIMARY),
            ),
        ])[0];
    }

    private function extractor(): AiServiceFactoryWatchSignalExtractor
    {
        return new AiServiceFactoryWatchSignalExtractor(
            $this->createMock(\Ai\Domain\Services\AiServiceFactoryInterface::class),
            new WatchPromptCatalog(),
        );
    }

    private function editor(): AiServiceFactoryWatchSignalEditor
    {
        return new AiServiceFactoryWatchSignalEditor(
            $this->createMock(\Ai\Domain\Services\AiServiceFactoryInterface::class),
            new WatchPromptCatalog(),
        );
    }
}

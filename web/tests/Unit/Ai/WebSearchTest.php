<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\WebSearch;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class WebSearchTest extends TestCase
{
    public function testSearchDefaultsToSummaryModeAndUsesProviderCredits(): void
    {
        $provider = new RecordingWebResearchProvider(
            searchResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'web' => [
                        [
                            'url' => 'https://example.com/news',
                            'title' => 'Example news',
                            'description' => 'Fresh result',
                            'summary' => 'Summary content',
                        ],
                    ],
                ],
                'creditsUsed' => 3,
            ], creditsUsed: 3)
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->expects(self::once())
            ->method('calculate')
            ->with(
                3,
                self::callback(static fn(Model $model): bool => $model->value === 'web_research')
            )
            ->willReturn(new CreditCount(12));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'query' => 'actualite IA',
            'region_profile' => 'world',
        ]);

        self::assertSame('actualite IA', $provider->lastSearchPayload['query']);
        self::assertSame(5, $provider->lastSearchPayload['limit']);
        self::assertSame([['type' => 'summary']], $provider->lastSearchPayload['scrapeOptions']['formats']);
        self::assertSame(12, $response->cost->jsonSerialize());

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('runtime_context', $payload);
        self::assertSame('actualite IA', $payload['web_search']['query']);
        self::assertSame('Example news', $payload['web_search']['results']['web'][0]['title']);
    }

    public function testAWorkspaceWithoutCreditGetsAResultNotAProviderCall(): void
    {
        $provider = new RecordingWebResearchProvider();
        $calc = $this->createMock(CostCalculator::class);
        $billing = $this->createMock(BillingService::class);
        $billing->method('assertCanConsume')->willThrowException(new InsufficientCreditsException());
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true, billing: $billing);

        try {
            $tool->call($conversation, $workspace, $user, params: ['query' => 'anything']);
            self::fail('A paid search must be refused before the provider is called.');
        } catch (CallException $error) {
            // The model gets a result it can answer around; before, the
            // provider was called first and the cost settled afterwards.
            self::assertStringContainsString('Not enough credit', $error->getMessage());
            self::assertSame([], $provider->lastSearchPayload);
        }
    }

    public function testSnippetsModeDoesNotRequestPageMarkdownOrSummary(): void
    {
        $provider = new RecordingWebResearchProvider(
            searchResponse: new WebResearchResponse(['success' => true, 'data' => ['web' => []]])
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->willReturn(new CreditCount(1));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true);

        $tool->call($conversation, $workspace, $user, params: [
            'query' => 'pricing',
            'content_mode' => 'snippets',
            'limit' => 50,
            'region_profile' => 'world',
        ]);

        self::assertSame(10, $provider->lastSearchPayload['limit']);
        self::assertArrayNotHasKey('scrapeOptions', $provider->lastSearchPayload);
    }

    public function testCurrentNewsSearchReplacesModelInventedPastDate(): void
    {
        $provider = new RecordingWebResearchProvider(
            searchResponse: new WebResearchResponse(['success' => true, 'data' => ['web' => []]])
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->willReturn(new CreditCount(1));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        Fixtures::userMessage($conversation, $user, "Quelle est l'actualite de l'IA ?");

        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true);
        $response = $tool->call($conversation, $workspace, $user, params: [
            'query' => 'actualite intelligence artificielle novembre 2024',
        ]);

        $currentYear = date('Y');
        self::assertStringContainsString($currentYear, $provider->lastSearchPayload['query']);
        self::assertStringNotContainsString('2024', $provider->lastSearchPayload['query']);
        if ((int) date('n') !== 11) {
            self::assertStringNotContainsString('novembre', strtolower($provider->lastSearchPayload['query']));
        }

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            'actualite intelligence artificielle novembre 2024',
            $payload['runtime_context']['web_search_request']['original_query']
        );
    }

    public function testFreshnessAndSourceModeAreMappedToProviderPayload(): void
    {
        $provider = new RecordingWebResearchProvider(
            searchResponse: new WebResearchResponse(['success' => true, 'data' => ['news' => []]])
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->willReturn(new CreditCount(1));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true);

        $tool->call($conversation, $workspace, $user, params: [
            'query' => 'AI policy',
            'freshness' => 'week',
            'source_mode' => 'news',
            'region_profile' => 'world',
        ]);

        self::assertSame('sbd:1,qdr:w', $provider->lastSearchPayload['tbs']);
        self::assertSame(['news'], $provider->lastSearchPayload['sources']);
    }

    public function testRegionalSearchFallsBackToWorldAndDeduplicatesCitations(): void
    {
        $provider = new RecordingWebResearchProvider(
            searchResponse: [
                new WebResearchResponse([
                    'success' => true,
                    'data' => [
                        'web' => [
                            ['url' => 'https://example.com/a', 'title' => 'Regional'],
                        ],
                    ],
                    'creditsUsed' => 1,
                ], creditsUsed: 1),
                new WebResearchResponse([
                    'success' => true,
                    'data' => [
                        'web' => [
                            ['url' => 'https://example.com/a/', 'title' => 'Duplicate'],
                            ['url' => 'https://example.com/b', 'title' => 'World'],
                        ],
                    ],
                    'creditsUsed' => 2,
                ], creditsUsed: 2),
            ]
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->expects(self::once())->method('calculate')->with(3, self::anything())->willReturn(new CreditCount(3));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'query' => 'fintech news',
            'limit' => 5,
        ]);

        self::assertCount(2, $provider->searchPayloads);
        self::assertSame('CI', $provider->searchPayloads[0]['country']);
        self::assertArrayNotHasKey('country', $provider->searchPayloads[1]);

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $payload['web_search']['results']['web']);
        self::assertTrue($payload['web_search']['search_strategy']['regional_first']);
        self::assertTrue($payload['web_search']['search_strategy']['world_fallback']);
        self::assertSame('S1', $payload['web_search']['citations'][0]['id']);
    }

    public function testIncludeAndExcludeDomainsAreMutuallyExclusive(): void
    {
        $provider = new RecordingWebResearchProvider();
        $calc = $this->createMock(CostCalculator::class);

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true);

        $this->expectException(CallException::class);
        $tool->call($conversation, $workspace, $user, params: [
            'query' => 'AI policy',
            'include_domains' => ['example.com'],
            'exclude_domains' => ['example.org'],
        ]);
    }

    public function testExplicitUserDateIsPreservedForCurrentSearchWords(): void
    {
        $provider = new RecordingWebResearchProvider(
            searchResponse: new WebResearchResponse(['success' => true, 'data' => ['web' => []]])
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->willReturn(new CreditCount(1));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        Fixtures::userMessage($conversation, $user, "Quelle etait l'actualite de l'IA en novembre 2024 ?");

        $tool = new WebSearch($provider, new WebResearchResultNormalizer(), $calc, true);
        $response = $tool->call($conversation, $workspace, $user, params: [
            'query' => 'actualite intelligence artificielle novembre 2024',
        ]);

        self::assertSame('actualite intelligence artificielle novembre 2024', $provider->lastSearchPayload['query']);

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('original_query', $payload['runtime_context']['web_search_request']);
    }
}

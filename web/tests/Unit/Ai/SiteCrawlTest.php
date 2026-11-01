<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\SiteCrawl;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class SiteCrawlTest extends TestCase
{
    public function testSiteCrawlRequiresExplicitDestinationAndReturnsIt(): void
    {
        $provider = new RecordingWebResearchProvider(
            crawlResponse: new WebResearchResponse([
                'success' => true,
                'id' => 'crawl-job-1',
                'status' => 'scraping',
                'creditsUsed' => 2,
            ], id: 'crawl-job-1', creditsUsed: 2)
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->willReturn(new CreditCount(2));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new SiteCrawl($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com',
            'limit' => 10,
            'destination_type' => 'work_folder',
            'destination_id' => 'folder-1',
        ]);

        self::assertSame(10, $provider->lastCrawlPayload['limit']);
        self::assertStringContainsString('"job_id":"crawl-job-1"', $response->content);
        self::assertStringContainsString('"type":"work_folder"', $response->content);
        self::assertStringContainsString('"id":"folder-1"', $response->content);
    }

    public function testSiteCrawlRequiresConfirmationOverDefaultLimit(): void
    {
        $provider = new RecordingWebResearchProvider();
        $calc = $this->createMock(CostCalculator::class);

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new SiteCrawl($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $this->expectException(CallException::class);
        $this->expectExceptionMessage('confirmation');

        $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com',
            'limit' => 30,
            'destination_type' => 'assistant_dataset',
            'destination_id' => 'assistant-1',
        ]);
    }
}

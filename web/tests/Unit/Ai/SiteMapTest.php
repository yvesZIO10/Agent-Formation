<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\SiteMap;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class SiteMapTest extends TestCase
{
    public function testSiteMapReturnsPreviewUrlsWithLimit(): void
    {
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse([
                'success' => true,
                'links' => [
                    ['url' => 'https://example.com/a', 'title' => 'A'],
                    ['url' => 'https://example.com/b', 'title' => 'B'],
                ],
            ])
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->willReturn(new CreditCount(1));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new SiteMap($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com',
            'limit' => 1,
        ]);

        self::assertSame(1, $provider->lastMapPayload['limit']);
        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload['site_map']['links']);
        self::assertSame('https://example.com/a', $payload['site_map']['links'][0]['url']);
    }
}

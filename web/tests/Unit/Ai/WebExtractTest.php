<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\WebExtract;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class WebExtractTest extends TestCase
{
    public function testExtractsStructuredJsonFromMultipleUrls(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
            ],
        ];
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: [
                new WebResearchResponse([
                    'success' => true,
                    'data' => [
                        'json' => ['name' => 'First'],
                        'markdown' => '# First',
                        'metadata' => ['title' => 'First page'],
                    ],
                    'creditsUsed' => 2,
                ], creditsUsed: 2),
                new WebResearchResponse([
                    'success' => true,
                    'data' => [
                        'json' => ['name' => 'Second'],
                        'metadata' => ['title' => 'Second page'],
                    ],
                    'creditsUsed' => 3,
                ], creditsUsed: 3),
            ]
        );
        $calc = $this->createMock(CostCalculator::class);
        $calc->expects(self::once())->method('calculate')->with(5, self::anything())->willReturn(new CreditCount(5));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebExtract(
            $provider,
            new WebResearchResultNormalizer(),
            new WebResearchUrlGuard(),
            $calc,
            true,
            5
        );

        $response = $tool->call($conversation, $workspace, $user, params: [
            'urls' => ['https://example.com/one', 'https://example.com/two'],
            'prompt' => 'Extract the product name.',
            'schema' => $schema,
            'include_markdown' => true,
        ]);

        self::assertCount(2, $provider->scrapePayloads);
        self::assertSame('https://example.com/one', $provider->scrapePayloads[0]['url']);
        self::assertSame([
            [
                'type' => 'json',
                'prompt' => 'Extract the product name.',
                'schema' => $schema,
            ],
            'markdown',
        ], $provider->scrapePayloads[0]['formats']);

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(5, $payload['web_extract']['credits_used']);
        self::assertSame(['name' => 'First'], $payload['web_extract']['results'][0]['json']);
        self::assertSame('# First', $payload['web_extract']['results'][0]['markdown']);
        self::assertSame(['name' => 'Second'], $payload['web_extract']['results'][1]['json']);
    }

    public function testReturnsPartialErrorsWhenOneUrlFails(): void
    {
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: [
                new WebResearchRequestException('Blocked', 429),
                new WebResearchResponse([
                    'success' => true,
                    'data' => [
                        'json' => ['ok' => true],
                        'metadata' => ['title' => 'Available'],
                    ],
                    'creditsUsed' => 1,
                ], creditsUsed: 1),
            ]
        );
        $calc = $this->createMock(CostCalculator::class);
        $calc->expects(self::once())->method('calculate')->with(1, self::anything())->willReturn(new CreditCount(1));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebExtract(
            $provider,
            new WebResearchResultNormalizer(),
            new WebResearchUrlGuard(),
            $calc,
            true,
            5
        );

        $response = $tool->call($conversation, $workspace, $user, params: [
            'urls' => ['https://example.com/blocked', 'https://example.com/ok'],
            'prompt' => 'Extract availability.',
        ]);

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            'Web extraction failed for this URL.',
            $payload['web_extract']['results'][0]['error'],
        );
        self::assertSame(
            'web_extract_request_failed',
            $payload['web_extract']['results'][0]['error_code'],
        );
        self::assertSame(429, $payload['web_extract']['results'][0]['status_code']);
        self::assertSame(['ok' => true], $payload['web_extract']['results'][1]['json']);
    }

    public function testFailsWhenEveryUrlFails(): void
    {
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: [
                new WebResearchRequestException('Timeout', 504),
            ]
        );
        $calc = $this->createMock(CostCalculator::class);

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebExtract(
            $provider,
            new WebResearchResultNormalizer(),
            new WebResearchUrlGuard(),
            $calc,
            true,
            5
        );

        $this->expectException(CallException::class);
        $tool->call($conversation, $workspace, $user, params: [
            'urls' => ['https://example.com/down'],
            'prompt' => 'Extract availability.',
        ]);
    }

    public function testRejectsPrivateUrls(): void
    {
        $provider = new RecordingWebResearchProvider();
        $calc = $this->createMock(CostCalculator::class);

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebExtract(
            $provider,
            new WebResearchResultNormalizer(),
            new WebResearchUrlGuard(),
            $calc,
            true,
            5
        );

        $this->expectException(CallException::class);
        $tool->call($conversation, $workspace, $user, params: [
            'urls' => ['http://127.0.0.1/private'],
            'prompt' => 'Extract anything.',
        ]);
    }
}

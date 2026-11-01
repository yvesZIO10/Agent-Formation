<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\WebRead;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class WebReadTest extends TestCase
{
    public function testReadsQuestionModeWithSafeUrl(): void
    {
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'answer' => 'The page says pricing is monthly.',
                    'metadata' => ['title' => 'Pricing'],
                ],
                'creditsUsed' => 2,
            ], creditsUsed: 2)
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->expects(self::once())->method('calculate')->with(2, self::anything())->willReturn(new CreditCount(2));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebRead($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com/pricing',
            'mode' => 'question',
            'question' => 'What does it say about pricing?',
        ]);

        self::assertSame('https://example.com/pricing', $provider->lastScrapePayload['url']);
        self::assertSame(
            ['type' => 'question', 'question' => 'What does it say about pricing?'],
            $provider->lastScrapePayload['formats'][0]
        );

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('question', $payload['web_read']['mode']);
        self::assertStringContainsString('monthly', $payload['web_read']['content']);
    }

    public function testRejectsPrivateAndLocalUrls(): void
    {
        $provider = new RecordingWebResearchProvider();
        $calc = $this->createMock(CostCalculator::class);

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebRead($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $this->expectException(CallException::class);
        $tool->call($conversation, $workspace, $user, params: [
            'url' => 'http://169.254.169.254/latest/meta-data',
        ]);
    }

    public function testReadsImagesModeWithTagOptions(): void
    {
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'images' => ['https://example.com/hero.png'],
                    'metadata' => ['title' => 'Gallery'],
                ],
                'creditsUsed' => 3,
            ], creditsUsed: 3)
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->with(3, self::anything())->willReturn(new CreditCount(3));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebRead($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com/gallery',
            'mode' => 'images',
            'only_main_content' => false,
            'include_tags' => ['img', 'picture'],
            'exclude_tags' => ['script'],
        ]);

        self::assertSame(['images'], $provider->lastScrapePayload['formats']);
        self::assertFalse($provider->lastScrapePayload['onlyMainContent']);
        self::assertSame(['img', 'picture'], $provider->lastScrapePayload['includeTags']);
        self::assertSame(['script'], $provider->lastScrapePayload['excludeTags']);

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('images', $payload['web_read']['mode']);
        self::assertSame(['https://example.com/hero.png'], $payload['web_read']['images']);
    }

    public function testReadsScreenshotModeKeepsBase64Images(): void
    {
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'screenshot' => 'data:image/png;base64,abc123',
                    'metadata' => ['title' => 'Screenshot'],
                ],
                'creditsUsed' => 5,
            ], creditsUsed: 5)
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->with(5, self::anything())->willReturn(new CreditCount(5));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebRead($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com/screen',
            'mode' => 'screenshot',
        ]);

        self::assertSame(['screenshot'], $provider->lastScrapePayload['formats']);
        self::assertFalse($provider->lastScrapePayload['removeBase64Images']);

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('data:image/png;base64,abc123', $payload['web_read']['screenshot']);
        self::assertStringContainsString('abc123', $payload['web_read']['content']);
    }

    public function testReadsJsonModeWithSchemaAndPrompt(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'price' => ['type' => 'string'],
            ],
        ];
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'json' => ['price' => '$29'],
                    'metadata' => ['title' => 'Pricing'],
                ],
                'creditsUsed' => 4,
            ], creditsUsed: 4)
        );

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->with(4, self::anything())->willReturn(new CreditCount(4));

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebRead($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $response = $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com/pricing',
            'mode' => 'json',
            'json_prompt' => 'Extract the listed price.',
            'json_schema' => $schema,
        ]);

        self::assertSame([
            'type' => 'json',
            'schema' => $schema,
            'prompt' => 'Extract the listed price.',
        ], $provider->lastScrapePayload['formats'][0]);

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('json', $payload['web_read']['mode']);
        self::assertSame(['price' => '$29'], $payload['web_read']['json']);
    }

    public function testJsonModeRequiresPromptOrSchema(): void
    {
        $provider = new RecordingWebResearchProvider();
        $calc = $this->createMock(CostCalculator::class);

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebRead($provider, new WebResearchResultNormalizer(), new WebResearchUrlGuard(), $calc, true);

        $this->expectException(CallException::class);
        $tool->call($conversation, $workspace, $user, params: [
            'url' => 'https://example.com/pricing',
            'mode' => 'json',
        ]);
    }
}

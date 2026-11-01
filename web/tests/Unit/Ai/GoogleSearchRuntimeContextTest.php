<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\GoogleSearch;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ReflectionMethod;

final class GoogleSearchRuntimeContextTest extends TestCase
{
    private string $previousTimezone;

    protected function setUp(): void
    {
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
    }

    public function testSystemInstructionsExposeAuthoritativeRuntimeDate(): void
    {
        $tool = $this->tool();
        $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');

        $instructions = $tool->getSystemInstructions();

        self::assertNotNull($instructions);
        self::assertStringContainsString($today, $instructions);
        self::assertStringContainsString('Current runtime date', $instructions);
        self::assertStringContainsString('authoritative', $instructions);
    }

    public function testSearchResultIsWrappedWithRuntimeDateContext(): void
    {
        $tool = $this->tool();
        $method = new ReflectionMethod(GoogleSearch::class, 'withRuntimeContext');
        $method->setAccessible(true);

        $content = $method->invoke($tool, '{"organic":[{"title":"Example"}]}', [
            'query' => 'actualité du jour',
            'hl' => 'fr',
            'gl' => 'fr',
        ]);

        $payload = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');

        self::assertSame($today, $payload['runtime_context']['date']);
        self::assertSame('UTC', $payload['runtime_context']['timezone']);
        self::assertSame('actualité du jour', $payload['runtime_context']['search_request']['query']);
        self::assertSame('Example', $payload['google_search']['organic'][0]['title']);
    }

    private function tool(): GoogleSearch
    {
        return new GoogleSearch(
            $this->createMock(ClientInterface::class),
            $this->createMock(RequestFactoryInterface::class),
            $this->createMock(StreamFactoryInterface::class),
            $this->createMock(CostCalculator::class),
            'serper-key',
            true
        );
    }
}

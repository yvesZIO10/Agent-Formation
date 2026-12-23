<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\AiModels;
use Ai\Application\ClaudeCatalog;
use Ai\Application\LlmGateway;
use Ai\Domain\Entities\AiModelEntity;
use Ai\Infrastructure\OpenRouterCatalog;
use Billing\Application\Services\CreditRates;
use ReflectionMethod;

/** The Claude models come by themselves, from Anthropic's list; no test reaches Anthropic or OpenRouter. */
final class ClaudeCatalogTest extends HttpTestCase
{
    /** @param list<string> $off How the thinking can be turned off. */
    private static function listed(string $id, string $line, array $off = [], bool $recent = true): array
    {
        $yes = ['supported' => true];
        $efforts = $recent ? array_fill_keys(['low', 'medium', 'high', 'xhigh', 'max'], $yes) : [];

        return [
            'id' => $id, 'display_name' => 'Claude ' . $id, 'line' => $line, 'lifecycle' => 'active', 'max_input_tokens' => 1_000_000,
            'capabilities' => [
                'effort' => $efforts + ['supported' => $recent],
                'thinking' => ['supported' => true, 'types' => ['adaptive' => ['supported' => $recent]] + array_fill_keys($off, $yes)],
                'context_management' => ['compact_20260112' => ['supported' => $recent]],
            ],
        ];
    }

    private static function priced(string $id): array
    {
        return OpenRouterCatalog::facts(['id' => 'anthropic/' . $id, 'architecture' => ['output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.000004', 'completion' => '0.00002', 'input_cache_read' => '0.0000002', 'input_cache_write' => '0.000005']], false);
    }

    /** @param list<array<string,mixed>> $listed */
    private function sync(array $listed): int
    {
        $relay = $this->createStub(ClaudeRelay::class);
        $relay->method('models')->willReturn($listed);
        $prices = $this->createStub(OpenRouterCatalog::class);
        $prices->method('all')->willReturn(['fetched_at' => time(), 'models' => array_map(self::priced(...), ['claude-opus-5.6', 'claude-fable-5.3', 'claude-opus-4.8', 'claude-haiku-4.5'])]);

        return (new ClaudeCatalog($relay, $prices, $this->service(AiModels::class), $this->em(), sys_get_temp_dir()))->sync();
    }

    private function model(string $key): ?AiModelEntity
    {
        return $this->service(AiModels::class)->find('anthropic', $key);
    }

    /** @return list<array<string,mixed>> */
    private static function catalog(): array
    {
        return [
            self::listed('claude-opus-5-7', 'opus'),
            self::listed('claude-fable-5-3', 'fable'),
            self::listed('claude-opus-5-6', 'opus'),
            self::listed('claude-fable-5-2', 'fable'),
            self::listed('claude-haiku-5-5', 'haiku', ['disabled']),
            self::listed('claude-opus-5-5', 'opus'),
            self::listed('claude-opus-4-8', 'opus', ['disabled']),
            self::listed('claude-haiku-4-5-20251001', 'haiku', ['disabled'], recent: false),
        ];
    }

    public function testANewVersionTakesTheSettingsOfTheOneBefore(): void
    {
        $plan = '01890000-0000-7000-8000-000000000001';
        $this->model('claude-opus-5-5')?->offerTo([$plan]);
        $this->model('claude-fable-5-2')?->configure(null, null, false, null, null, null);
        $this->em()->flush();

        self::assertSame(4, $this->sync(self::catalog()));
        self::assertSame(0, $this->sync(self::catalog()), 'read again, nothing is added twice');

        $opus = $this->model('claude-opus-5-6');
        self::assertNotNull($opus);
        self::assertSame([true, [$plan], ['low', 'medium', 'high'], true], [$opus->isEnabled(), $opus->getPlans(), $opus->getEfforts(), $opus->canConverse()]);
        self::assertFalse($this->model('claude-fable-5-3')?->isEnabled(), 'its line was turned off');
        self::assertFalse($this->model('claude-opus-4-8')?->isEnabled(), 'an older version is listed, off');
        self::assertFalse($this->model('claude-haiku-4-5-20251001')?->canConverse());
        self::assertNull($this->model('claude-opus-5-7'), 'no price known yet: its tokens would be free');
        self::assertFalse($this->model('claude-sonnet-5-5')?->isEnabled(), 'no longer served by Anthropic');
        self::assertTrue($this->model('claude-opus-5-5')?->isEnabled());

        $rates = $this->service(CreditRates::class);
        $lines = array_column($rates->lines(), null, 'key');
        foreach (['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.2, 'cache_write' => 5.0] as $part => $cost) {
            self::assertEqualsWithDelta($cost, $lines["anthropic/claude-opus-5-6:{$part}"]['cost_usd'], 1e-9);
        }
    }

    public function testEachModelGetsAThinkingItAccepts(): void
    {
        $this->sync(self::catalog());
        $payload = fn(string $key, array $options): array => (new ReflectionMethod(LlmGateway::class, 'buildPayload'))
            ->invoke($this->service(LlmGateway::class), $this->model($key), [], $options + ['max_tokens' => 1000], false);

        self::assertSame(['type' => 'disabled'], $payload('claude-haiku-5-5', ['thinking' => ['type' => 'between_tools']])['thinking']);

        $opus = $payload('claude-opus-5-6', ['thinking' => ['type' => 'disabled']]);
        self::assertSame([LlmGateway::THINKING, 'low'], [$opus['thinking'], $opus['output_config']['effort']]);
        self::assertGreaterThan(1000, $opus['max_tokens']);
        self::assertSame(LlmGateway::THINKING, $payload('claude-opus-5-6', [])['thinking'], 'a changed history is not refused');
        self::assertArrayNotHasKey('thinking', $payload('claude-haiku-5-5', []));
    }
}

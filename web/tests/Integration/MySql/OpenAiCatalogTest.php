<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\AiModels;
use Ai\Application\LlmGateway;
use Ai\Application\OpenAiCatalog;
use Ai\Domain\Entities\AiModelEntity;
use Ai\Infrastructure\OpenRouterCatalog;
use Billing\Application\Services\CreditRates;
use ReflectionMethod;

/** The GPT models of OpenAI's own list join the choices of the chats; no test reaches OpenAI or OpenRouter. */
final class OpenAiCatalogTest extends HttpTestCase
{
    /** @param list<string>|null $efforts */
    private static function entry(string $key, ?array $efforts = ['high', 'medium', 'low', 'none'], bool $mandatory = false): array
    {
        return OpenRouterCatalog::facts(['id' => 'openai/' . $key, 'name' => 'OpenAI: ' . strtoupper($key), 'architecture' => ['output_modalities' => ['text']],
            'supported_parameters' => ['tools'], 'endpoints' => ['/api/v1/messages'],
            'reasoning' => $efforts === null ? null : ['mandatory' => $mandatory, 'supported_efforts' => $efforts, 'default_effort' => 'medium'],
            'pricing' => ['prompt' => '0.000001', 'completion' => '0.000005', 'input_cache_read' => '0.0000001']], false);
    }

    private function sync(string ...$listed): int
    {
        $relay = $this->createStub(ClaudeRelay::class);
        $relay->method('models')->willReturn(array_map(static fn(string $id): array => ['id' => $id], $listed));
        $prices = $this->createStub(OpenRouterCatalog::class);
        $prices->method('all')->willReturn(['fetched_at' => time(), 'models' => [
            self::entry('gpt-6-sol'), self::entry('gpt-6.2-sol', ['max', 'low'], true), self::entry('gpt-99-luna'), self::entry('gpt-99-luna:batch'), self::entry('gpt-audio', null),
        ]]);

        return (new OpenAiCatalog($relay, $prices, $this->service(AiModels::class), $this->em(), sys_get_temp_dir()))->sync();
    }

    private function model(string $key): ?AiModelEntity
    {
        return $this->service(AiModels::class)->find('openai', $key);
    }

    public function testTheNewestOfEachLineIsOfferedWithItsLevelsAndItsPrice(): void
    {
        self::assertSame(3, $this->sync('gpt-6-sol', 'gpt-6.2-sol', 'gpt-99-luna', 'gpt-audio', 'gpt-live-1.1'));

        self::assertSame([true, true, false], [$this->model('gpt-99-luna')?->isEnabled(), $this->model('gpt-6.2-sol')?->isEnabled(), $this->model('gpt-6-sol')?->isEnabled()]);
        self::assertNull($this->model('gpt-audio'), 'without a level of reasoning, not one of ours');
        $luna = $this->model('gpt-99-luna');
        self::assertSame(['GPT-99-LUNA', true, ['none', 'low', 'medium', 'high']], [$luna->getLabel(), $luna->canConverse(), $luna->getEfforts()]);
        $costs = array_column($this->service(CreditRates::class)->lines(), 'cost_usd', 'key');
        // Without a price of its own, what is written in the cache is paid as what is read, never free.
        foreach (['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.0] as $part => $cost) {
            self::assertEqualsWithDelta($cost, $costs["openai/gpt-99-luna:{$part}"], 1e-9);
        }

        // What the administrator set stays; a model OpenAI stops serving is turned off.
        $luna->configure(null, null, false, null, null, null);
        self::assertSame(0, $this->sync('gpt-6-sol', 'gpt-99-luna'));
        self::assertSame([false, false], [$this->model('gpt-99-luna')->isEnabled(), $this->model('gpt-6.2-sol')->isEnabled()]);
    }

    /** What a request asks of the reasoning, for each provider. */
    public function testEachProviderIsAskedForTheLevelInItsOwnWords(): void
    {
        $this->sync('gpt-6.2-sol', 'gpt-99-luna');
        $open = static fn(array $reasoning): AiModelEntity => new AiModelEntity('openrouter', 'x/y', 'llm', 'Y', ['reasoning' => $reasoning]);
        $gemini = $open(['mandatory' => true, 'supported_efforts' => ['high', 'low']]);
        $free = $open(['mandatory' => false, 'supported_efforts' => ['high', 'low', 'minimal', 'none']]);
        $payload = new ReflectionMethod(LlmGateway::class, 'buildPayload');
        $asked = fn(AiModelEntity $model, array $options): array => array_intersect_key(
            $payload->invoke($this->service(LlmGateway::class), $model, [], $options + ['max_tokens' => 100], false),
            ['thinking' => 1, 'output_config' => 1, 'max_tokens' => 1],
        );
        $level = static fn(string $effort): array => ['output_config' => ['effort' => $effort], 'thinking' => ['type' => 'adaptive']];
        $atOnce = ['thinking' => ['type' => 'disabled']];

        self::assertEquals(['max_tokens' => 100, 'output_config' => ['effort' => 'high']], $asked($this->model('gpt-99-luna'), $level('high')));
        self::assertEquals(['max_tokens' => 100, 'output_config' => ['effort' => 'none']], $asked($this->model('gpt-99-luna'), $atOnce));
        self::assertEquals(['max_tokens' => 4196, 'output_config' => ['effort' => 'low']], $asked($this->model('gpt-6.2-sol'), $atOnce), 'it always reasons: with room for it');
        self::assertEquals(['max_tokens' => 100, 'output_config' => ['effort' => 'high']], $asked($free, $level('high')));
        // OpenRouter refuses these two in `output_config`.
        self::assertEquals(['max_tokens' => 100, 'thinking' => ['type' => 'disabled']], $asked($free, $level('none')));
        self::assertEquals(['max_tokens' => 100, 'output_config' => ['effort' => 'low']], $asked($free, $level('minimal')));
        self::assertEquals(['max_tokens' => 100, 'thinking' => ['type' => 'disabled']], $asked($free, $atOnce));
        self::assertEquals(['max_tokens' => 4196, 'output_config' => ['effort' => 'low']], $asked($gemini, $atOnce));
    }
}

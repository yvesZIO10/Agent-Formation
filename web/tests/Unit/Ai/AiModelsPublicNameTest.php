<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\AiModels;
use Ai\Domain\Entities\AiModelEntity;
use PHPUnit\Framework\TestCase;

/** The picker shows a model by its own name, never by its supplier (the founder, 11/12). */
final class AiModelsPublicNameTest extends TestCase
{
    public function testTheSupplierBeforeTheColonIsDropped(): void
    {
        $model = new AiModelEntity('openrouter', 'openai/gpt-6.3-astra', 'llm', 'OpenAI: GPT-6.3 Astra', []);

        self::assertSame('GPT-6.3 Astra', AiModels::publicLabel($model, 5));
    }

    public function testTheMainModelsShowTheirNameWithoutTheirSupplier(): void
    {
        $model = new AiModelEntity('anthropic', 'claude-sonnet-5-5', 'llm', 'Claude Sonnet 5.5', []);

        self::assertSame('Sonnet 5.5', AiModels::publicLabel($model));
    }

    public function testTheNewestVersionOfferedTakesThePlaceOfItsLine(): void
    {
        $model = static fn(string $key, bool $converses = true, string $provider = 'anthropic'): AiModelEntity
            => new AiModelEntity($provider, $key, 'llm', $key, ['tools' => true, 'messages_api' => $converses]);
        $places = static fn(AiModelEntity ...$offered): array => array_map(
            static fn(AiModelEntity $m): string => $m->getModelKey(),
            array_filter(AiModels::byPublicKey(array_values($offered)), static fn(string $key): bool => !str_starts_with($key, 'demobox-model-'), ARRAY_FILTER_USE_KEY),
        );

        self::assertSame(
            ['demobox-fast' => 'claude-haiku-5-5', 'demobox-standard' => 'claude-sonnet-5-10', 'demobox-deep' => 'claude-opus-6'],
            $places(
                $model('claude-haiku-5-5'),
                $model('claude-haiku-4-5-20251001'),
                $model('claude-sonnet-5-6'),
                $model('claude-sonnet-5-10'),
                $model('claude-opus-5-6'),
                $model('claude-opus-6'),
                $model('claude-opus-7', converses: false),
                $model('anthropic/claude-sonnet-9', provider: 'openrouter'),
            ),
        );
        self::assertCount(2, AiModels::byPublicKey([$model('claude-sonnet-5-5'), $model('claude-sonnet-5-6')]), 'the older one is still offered');
        self::assertSame(['demobox-standard' => 'claude-sonnet-5-5'], $places($model('claude-sonnet-5-5')), 'the newest turned off, the one before takes the place back');
    }

    public function testANameWithoutSupplierStaysAsItIs(): void
    {
        $model = new AiModelEntity('openrouter', 'amazon/ergo-1.0', 'llm', 'Amazon Ergo', []);

        self::assertSame('Amazon Ergo', AiModels::publicLabel($model, 5));
    }

    public function testADescriptionThatNamesItsSupplierIsNotShown(): void
    {
        $model = new AiModelEntity('openrouter', 'openai/gpt-6.3-astra', 'llm', 'OpenAI: GPT-6.3 Astra', []);
        $model->configure(null, 'GPT-6.3 Astra is the flagship model from OpenAI.', null, null, null, null);
        self::assertNull(AiModels::publicDescription($model));

        $model->configure(null, 'Raisonne longtemps sur les tâches complexes.', null, null, null, null);
        self::assertSame('Raisonne longtemps sur les tâches complexes.', AiModels::publicDescription($model));
    }
}

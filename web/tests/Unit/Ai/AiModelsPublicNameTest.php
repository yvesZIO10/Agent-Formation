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
        self::assertSame('demobox-standard', AiModels::publicKey($model), 'the key a thread keeps does not change');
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

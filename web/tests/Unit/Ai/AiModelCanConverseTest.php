<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\AiModelEntity;
use PHPUnit\Framework\TestCase;

/** A model that draws is an image maker: never offered in the chat (seen on 11/12 with Nano Banana 3). */
final class AiModelCanConverseTest extends TestCase
{
    public function testAModelThatDrawsDoesNotConverse(): void
    {
        $facts = ['type' => 'llm', 'tools' => true, 'messages_api' => true];

        self::assertTrue((new AiModelEntity('openrouter', 'openai/gpt-6.3-astra', 'llm', 'GPT-6.3 Astra', $facts + ['output' => ['text']]))->canConverse());
        self::assertFalse((new AiModelEntity('openrouter', 'google/gemini-nano-banana-3', 'llm', 'Nano Banana 3', $facts + ['output' => ['image', 'text']]))->canConverse());
    }
}

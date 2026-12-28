<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\AiModels;
use Ai\Domain\Entities\AiModelEntity;
use PHPUnit\Framework\TestCase;

/** `demobox-standard` and its sisters follow the newest version of their line. */
final class AiModelsPublicNameTest extends TestCase
{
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
}

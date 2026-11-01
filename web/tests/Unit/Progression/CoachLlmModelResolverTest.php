<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachLlmModelResolver;
use Shared\Infrastructure\Services\ModelRegistry;

final class CoachLlmModelResolverTest extends TestCase
{
    public function testStageSpecificModelsOverrideFallbackWithoutSharingCache(): void
    {
        $resolver = new CoachLlmModelResolver(
            $this->registry(),
            'fallback-model',
            'coaching-model',
            'planner-model',
            '',
            'evaluation-model',
            null,
            'memory-model',
            'roleplay-model'
        );

        self::assertSame('planner-model', $resolver->resolve(CoachLlmModelResolver::PURPOSE_PLANNER));
        self::assertSame('fallback-model', $resolver->resolve(CoachLlmModelResolver::PURPOSE_SESSION));
        self::assertSame('evaluation-model', $resolver->resolve(CoachLlmModelResolver::PURPOSE_EVALUATION));
        self::assertSame('fallback-model', $resolver->resolve(CoachLlmModelResolver::PURPOSE_REMEDIATION));
        self::assertSame('memory-model', $resolver->resolve(CoachLlmModelResolver::PURPOSE_MEMORY));
        self::assertSame('roleplay-model', $resolver->resolve(CoachLlmModelResolver::PURPOSE_ROLEPLAY));
        self::assertSame('coaching-model', $resolver->resolve(CoachLlmModelResolver::PURPOSE_COACHING));
        self::assertSame('fallback-model', $resolver->resolve('unknown-purpose'));
    }

    public function testAutoFallbackPrefersFastGeneralPurposeLlm(): void
    {
        $resolver = new CoachLlmModelResolver($this->registry([
            ['type' => 'llm', 'enabled' => true, 'key' => 'perplexity/sonar-pro'],
            ['type' => 'llm', 'enabled' => true, 'key' => 'openai/gpt-4o'],
            ['type' => 'llm', 'enabled' => true, 'key' => 'openai/gpt-4o-mini'],
        ]));

        self::assertSame('openai/gpt-4o-mini', $resolver->resolve());
    }

    public function testHardcodedFallbackIsUsedWhenRegistryHasNoEnabledLlm(): void
    {
        $resolver = new CoachLlmModelResolver($this->registry([
            ['type' => 'llm', 'enabled' => false, 'key' => 'openai/gpt-4o-mini'],
            ['type' => 'image', 'enabled' => true, 'key' => 'image-model'],
        ]));

        self::assertSame('openrouter/openai/gpt-6-luna', $resolver->resolve(CoachLlmModelResolver::PURPOSE_PLANNER));
    }

    /**
     * @param array<int,array<string,mixed>> $models
     */
    private function registry(array $models = []): ModelRegistry
    {
        $registry = $this
            ->getMockBuilder(ModelRegistry::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRegistry'])
            ->getMock();

        $registry
            ->method('getRegistry')
            ->willReturn([
                'directory' => [
                    [
                        'key' => 'test',
                        'models' => $models,
                    ],
                ],
            ]);

        return $registry;
    }
}

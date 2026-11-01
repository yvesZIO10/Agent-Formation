<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Billing\Domain\Services\BillingService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ProviderMigrationContractTest extends TestCase
{
    /** @dataProvider videoProcessors */
    public function testVideoProcessorInjectsBillingService(string $class): void
    {
        $constructor = (new ReflectionClass($class))->getConstructor();
        self::assertNotNull($constructor);

        $billing = array_values(array_filter(
            $constructor->getParameters(),
            static fn($parameter): bool => $parameter->getName() === 'billing'
        ));

        self::assertCount(1, $billing);
        self::assertSame(BillingService::class, (string) $billing[0]->getType());
    }

    public static function videoProcessors(): iterable
    {
        yield [\Ai\Infrastructure\Services\Luma\VideoWebhookProcessor::class];
        yield [\Ai\Infrastructure\Services\OpenAi\VideoWebhookProcessor::class];
        yield [\Ai\Infrastructure\Services\xAi\VideoUploadProcessor::class];
    }

    /** @dataProvider messageServiceFiles */
    public function testMigratedMessageServicesDoNotEmitLegacyChunks(string $file): void
    {
        $source = file_get_contents($file);
        self::assertIsString($source);
        self::assertStringNotContainsString('new Chunk(', $source);
        self::assertStringContainsString('new ToolResultPart(', $source);
    }

    public static function messageServiceFiles(): iterable
    {
        $root = dirname(__DIR__, 3);

        foreach (['Anthropic', 'Cohere', 'Ollama', 'OpenAi', 'xAi'] as $provider) {
            yield $provider => [$root . '/src/Ai/Infrastructure/Services/' . $provider . '/MessageService.php'];
        }
    }

    /** @dataProvider toolCallingMessageServiceFiles */
    public function testMessageServicesPropagateEveryToolAttachment(
        string $file
    ): void {
        $source = file_get_contents($file);
        self::assertIsString($source);
        self::assertStringContainsString(
            'yield from (new ToolResponseStream())->attachments($cr);',
            $source
        );
    }

    public static function toolCallingMessageServiceFiles(): iterable
    {
        $root = dirname(__DIR__, 3);
        $providers = [
            'Anthropic',
            'Cohere',
            'Custom',
            'Ollama',
            'OpenAi',
            'xAi',
        ];

        foreach ($providers as $provider) {
            yield $provider => [
                $root . '/src/Ai/Infrastructure/Services/'
                    . $provider . '/MessageService.php',
            ];
        }
    }
}

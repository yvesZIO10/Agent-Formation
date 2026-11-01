<?php

declare(strict_types=1);

namespace Tests\Unit\Plugin;

use Plugin\Domain\Context;
use Plugin\Domain\PluginInterface;
use Plugin\Domain\PluginWrapper;
use Plugin\Infrastructure\PluginModuleBootstrapper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

final class PluginModuleBootstrapperTest extends TestCase
{
    public function testSuccessfulBootClearsActivePluginContext(): void
    {
        $context = $this->context();
        $plugin = new class implements PluginInterface {
            public function boot(Context $context): void
            {
            }
        };
        $state = new class ($context) {
            public function __construct(public ?Context $context)
            {
            }
        };

        $this->boot(new PluginWrapper($context, $plugin), $state);

        self::assertNull($state->context);
    }

    public function testCatchablePluginFailureAlsoClearsContext(): void
    {
        $context = $this->context();
        $plugin = new class implements PluginInterface {
            public function boot(Context $context): void
            {
                throw new RuntimeException('Plugin boot failed');
            }
        };
        $state = new class ($context) {
            public function __construct(public ?Context $context)
            {
            }
        };

        $this->boot(new PluginWrapper($context, $plugin), $state);

        self::assertNull($state->context);
    }

    private function boot(PluginWrapper $wrapper, object $state): void
    {
        $reflection = new ReflectionClass(PluginModuleBootstrapper::class);
        $bootstrapper = $reflection->newInstanceWithoutConstructor();
        $debug = $reflection->getProperty('enableDebugging');
        $debug->setValue($bootstrapper, false);

        $method = new ReflectionMethod(PluginModuleBootstrapper::class, 'bootPlugin');
        $method->invoke($bootstrapper, $wrapper, $state);
    }

    private function context(): Context
    {
        return new Context(json_encode([
            'name' => 'avatawork/test-plugin',
            'type' => 'avatawork-plugin',
            'version' => '1.0.0',
            'title' => 'Test plugin',
            'require' => [
                'avatawork/composer' => '*',
            ],
            'extra' => [
                'entry_class' => 'Tests\\Support\\FakePlugin',
            ],
        ], JSON_THROW_ON_ERROR));
    }
}

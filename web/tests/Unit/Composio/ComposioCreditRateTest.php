<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Ai\Infrastructure\Services\CostCalculator;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * A Composio action is priced by one registry entry and one admin field.
 *
 * The point of going through the existing credit machinery rather than a
 * Composio-specific price is that the operator can leave the field empty
 * until real usage tells them what an action costs — and empty has to mean
 * free, not "some default nobody chose".
 */
final class ComposioCreditRateTest extends TestCase
{
    public function testTheRegistryDeclaresTheCapabilityAndItsRate(): void
    {
        $capability = $this->composioCapability();

        $this->assertSame('capability', $capability['type']);
        $this->assertSame(
            [['key' => 'composio', 'type' => null, 'unit' => 'action']],
            $capability['rates'],
            'The rate key is what the admin credits page and the calculator both look up.',
        );
        $this->assertLessThanOrEqual(
            255,
            strlen((string) $capability['description']),
            'The registry schema caps a description at 255 characters.',
        );
    }

    public function testAnUnpricedActionCostsNothing(): void
    {
        $this->assertSame(
            0.0,
            (float) $this->calculator([])->calculate(1, 'composio')->value,
            'An empty credit field must bill nothing, not fall back to a default.',
        );
    }

    public function testAPricedActionBillsThatRatePerAction(): void
    {
        $calculator = $this->calculator(['composio' => 0.5]);

        $this->assertSame(0.5, (float) $calculator->calculate(1, 'composio')->value);
        $this->assertSame(2.0, (float) $calculator->calculate(4, 'composio')->value);
    }

    /** @param array<string,float|int> $creditRates */
    private function calculator(array $creditRates): CostCalculator
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([
            [
                'key' => 'capabilities',
                'models' => [$this->composioCapability()],
            ],
        ]);

        return new CostCalculator($registry, $creditRates);
    }

    /** @return array<string,mixed> */
    private function composioCapability(): array
    {
        $registry = json_decode(
            (string) file_get_contents(
                dirname(__DIR__, 3) . '/config/registry/base.json'
            ),
            true,
        );

        foreach ($registry['directory'] ?? [] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if (($model['key'] ?? null) === 'composio') {
                    return $model;
                }
            }
        }

        $this->fail('The Composio capability is missing from the model registry.');
    }
}

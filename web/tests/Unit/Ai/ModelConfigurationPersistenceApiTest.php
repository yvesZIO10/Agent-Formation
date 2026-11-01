<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Admin\Api\Models\UpdateModelApi;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelRegistry;
use Somnambulist\Components\Validation\Factory;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class ModelConfigurationPersistenceApiTest extends TestCase
{
    public function testEveryEditableModelFieldSurvivesARegistryReload(): void
    {
        [$root, $registry] = $this->registryWithModel();

        $response = $this->update($registry, [
            'name' => 'Updated vision model',
            'description' => 'Updated description',
            'enabled' => false,
            'provider' => ['name' => 'Updated provider'],
            'vision' => true,
            'capabilities' => [
                'function_calling' => false,
                'streaming' => false,
                'reasoning' => [
                    'mode' => 'extended',
                    'effort' => ['options' => ['low', 'high']],
                ],
            ],
            'specs' => [
                'reasoning_level' => 4,
                'speed' => 5,
                'performance' => 3,
                'intelligence' => 4,
                'context_window' => 128000,
                'max_output_tokens' => 8192,
                'knowledge_cutoff' => 1735689600,
            ],
            'attributes' => [
                'deprecated' => false,
                'preview' => true,
                'turbo' => true,
            ],
        ]);

        $updated = json_decode((string) $response->getBody(), true);
        $this->assertUpdatedModel($updated);

        $reloaded = $this->registry($root);
        $this->assertUpdatedModel($reloaded['directory'][0]['models'][0]);
    }

    public function testMarkingAModelDeprecatedRemovesItFromThePersistedCatalogue(): void
    {
        [$root, $registry] = $this->registryWithModel();
        $this->update($registry, ['attributes' => ['deprecated' => true]]);
        self::assertSame([], $this->registry($root)['directory'][0]['models']);
    }

    public function testVisionCanBeEnabledAndDisabledAcrossSeparateRequests(): void
    {
        [$root, $registry] = $this->registryWithModel();

        $this->update($registry, ['vision' => true]);
        $reloaded = $this->registry($root);
        self::assertSame(
            ['text', 'image'],
            $reloaded['directory'][0]['models'][0]['modalities']['input']
        );

        $this->update($reloaded, ['vision' => false]);
        $reloaded = $this->registry($root);
        self::assertSame(
            ['text'],
            $reloaded['directory'][0]['models'][0]['modalities']['input']
        );
    }

    public function testBlankProviderAndOptionalSpecsCanBeRemoved(): void
    {
        [$root, $registry] = $this->registryWithModel();

        $this->update($registry, [
            'provider' => ['name' => ''],
            'specs' => [
                'reasoning_level' => null,
                'speed' => null,
                'performance' => null,
                'intelligence' => null,
                'context_window' => null,
                'max_output_tokens' => null,
                'knowledge_cutoff' => null,
            ],
        ]);

        $reloaded = $this->registry($root);
        $model = $reloaded['directory'][0]['models'][0];

        self::assertArrayNotHasKey('provider', $model);
        self::assertArrayNotHasKey('provider', $model['config']);
        self::assertArrayNotHasKey('specs', $model);
        self::assertSame(['text'], $model['modalities']['input']);
    }

    /** @param array<string,mixed> $changes */
    private function update(ModelRegistry $registry, array $changes): ResponseInterface
    {
        return (new UpdateModelApi(
            new Validator(new Factory()),
            $registry
        ))->handle(
            (new ServerRequest())->withParsedBody([
                'service' => 'test-service',
                'model' => 'test/vision-model',
                ...$changes,
            ])
        );
    }

    /** @param array<string,mixed> $model */
    private function assertUpdatedModel(array $model): void
    {
        self::assertSame('Updated vision model', $model['name']);
        self::assertSame('Updated description', $model['description']);
        self::assertFalse($model['enabled']);
        self::assertSame(['name' => 'Updated provider'], $model['provider']);
        self::assertSame('Updated provider', $model['config']['provider']);
        self::assertSame(['text', 'image'], $model['modalities']['input']);
        self::assertSame(['text'], $model['modalities']['output']);
        self::assertFalse($model['capabilities']['function_calling']);
        self::assertFalse($model['capabilities']['streaming']);
        self::assertSame(
            [
                'mode' => 'extended',
                'effort' => ['options' => ['low', 'high']],
            ],
            $model['capabilities']['reasoning']
        );
        self::assertSame(4, $model['specs']['reasoning_level']);
        self::assertSame(5, $model['specs']['speed']);
        self::assertSame(3, $model['specs']['performance']);
        self::assertSame(4, $model['specs']['intelligence']);
        self::assertSame(128000, $model['specs']['context_window']);
        self::assertSame(8192, $model['specs']['max_output_tokens']);
        self::assertSame(1735689600, $model['specs']['knowledge_cutoff']);
        self::assertFalse($model['attributes']['deprecated']);
        self::assertTrue($model['attributes']['preview']);
        self::assertTrue($model['attributes']['turbo']);
    }

    public function testFalPricesSurviveAReloadOfACatalogueModel(): void
    {
        // Un modèle du catalogue (base.json) ne garde de l'installation que quelques champs :
        // les prix relevés par app:sync:fal-pricing en font partie (23/09, ils se perdaient).
        $root = sys_get_temp_dir() . '/avatawork-model-registry-' . bin2hex(random_bytes(6));
        mkdir($root . '/config/registry', 0777, true);
        file_put_contents($root . '/config/registry/base.json', json_encode(['directory' => [['key' => 'falai', 'name' => 'fal', 'models' => [
            ['key' => 'fal-ai/latentsync', 'type' => 'video', 'enabled' => true, 'rates' => [['key' => 'fal-ai/latentsync', 'unit' => 'video']]],
        ]]]], JSON_THROW_ON_ERROR));
        $registry = $this->registry($root);
        $directory = $registry['directory'];
        $directory[0]['models'][0]['fal_pricing'] = ['unit' => 'seconds', 'unit_price' => 0.005, 'call_units' => 60.5];
        $registry['directory'] = $directory;
        $registry->save();

        self::assertSame(['unit' => 'seconds', 'unit_price' => 0.005, 'call_units' => 60.5], $this->registry($root)['directory'][0]['models'][0]['fal_pricing']);
    }

    /** @return array{string,ModelRegistry} */
    private function registryWithModel(): array
    {
        $root = sys_get_temp_dir() . '/avatawork-model-registry-' . bin2hex(random_bytes(6));
        $registryDir = $root . '/config/registry';
        mkdir($registryDir, 0777, true);

        $service = [
            'key' => 'test-service',
            'name' => 'Test service',
            'custom' => true,
            'models' => [],
        ];
        file_put_contents(
            $registryDir . '/base.json',
            json_encode(['directory' => [$service]], JSON_THROW_ON_ERROR)
        );

        $service['models'][] = [
            'custom' => true,
            'type' => 'llm',
            'key' => 'test/vision-model',
            'name' => 'Vision model',
            'provider' => ['name' => 'Initial provider'],
            'enabled' => true,
            'config' => ['provider' => 'Initial provider'],
            'modalities' => [
                'input' => ['text'],
                'output' => ['text'],
            ],
            'capabilities' => [
                'function_calling' => true,
                'streaming' => true,
                'reasoning' => ['mode' => 'optional'],
            ],
            'specs' => [
                'reasoning_level' => 2,
                'speed' => 2,
                'performance' => 2,
                'intelligence' => 2,
                'context_window' => 4096,
                'max_output_tokens' => 1024,
                'knowledge_cutoff' => 1704067200,
            ],
            'attributes' => [
                'deprecated' => false,
                'preview' => false,
                'turbo' => false,
            ],
        ];
        file_put_contents(
            $registryDir . '/registry.json',
            json_encode(['directory' => [$service]], JSON_THROW_ON_ERROR)
        );

        return [$root, $this->registry($root)];
    }

    private function registry(string $root): ModelRegistry
    {
        return new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $root,
            new ModelRegistrySecretCipher(
                InMemoryKeyEncryptionKeyProvider::oneVersion()
            )
        );
    }
}

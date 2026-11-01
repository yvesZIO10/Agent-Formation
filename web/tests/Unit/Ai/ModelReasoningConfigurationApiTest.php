<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Admin\Api\Models\UpdateModelApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelRegistry;
use Somnambulist\Components\Validation\Factory;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class ModelReasoningConfigurationApiTest extends TestCase
{
    public function testExplicitNullDisablesReasoningAndSurvivesRegistryReload(): void
    {
        [$root, $registry] = $this->registryWithModel([
            'mode' => 'extended',
            'effort' => ['options' => ['low', 'high']],
        ]);

        $response = $this->update($registry, null, true);
        $updated = json_decode((string) $response->getBody(), true);

        self::assertArrayNotHasKey('reasoning', $updated['capabilities']);
        self::assertArrayNotHasKey('reasoning_level', $updated['specs']);
        self::assertSame(5, $updated['specs']['speed']);

        $reloaded = $this->registry($root);
        $model = $reloaded['directory'][0]['models'][0];
        self::assertArrayNotHasKey('reasoning', $model['capabilities']);
        self::assertArrayNotHasKey('reasoning_level', $model['specs']);
        self::assertSame(5, $model['specs']['speed']);
    }

    public function testIncompleteEnabledProfileIsRejected(): void
    {
        [, $registry] = $this->registryWithModel(null);

        try {
            $this->update($registry, ['mode' => null]);
            self::fail('An incomplete reasoning profile must not be persisted.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::BAD_REQUEST, $exception->statusCode);
            self::assertSame('capabilities.reasoning', $exception->param);
        }
    }

    public function testRegistryHidesPreviouslyPersistedIncompleteProfiles(): void
    {
        [, $registry] = $this->registryWithModel(['mode' => null]);

        $model = $registry['directory'][0]['models'][0];
        self::assertArrayNotHasKey('reasoning', $model['capabilities']);
    }

    private function update(
        ModelRegistry $registry,
        mixed $reasoning,
        bool $useRealValidator = false
    ): \Psr\Http\Message\ResponseInterface {
        if ($useRealValidator) {
            $validator = new Validator(new Factory());
        } else {
            $validator = $this->createMock(Validator::class);
            $validator
                ->expects(self::once())
                ->method('validateRequest');
        }

        return (new UpdateModelApi($validator, $registry))->handle(
            (new ServerRequest())->withParsedBody([
                'service' => 'test-service',
                'model' => 'test/reasoning-model',
                'capabilities' => [
                    'reasoning' => $reasoning,
                ],
            ])
        );
    }

    /** @return array{string,ModelRegistry} */
    private function registryWithModel(mixed $reasoning): array
    {
        $root = sys_get_temp_dir() . '/avatawork-reasoning-registry-' . bin2hex(random_bytes(6));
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

        $capabilities = [];
        if ($reasoning !== null) {
            $capabilities['reasoning'] = $reasoning;
        }

        $service['models'][] = [
            'custom' => true,
            'type' => 'llm',
            'key' => 'test/reasoning-model',
            'name' => 'Reasoning model',
            'capabilities' => $capabilities,
            'specs' => [
                'reasoning_level' => 4,
                'speed' => 5,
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

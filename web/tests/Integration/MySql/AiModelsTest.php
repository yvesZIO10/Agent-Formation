<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Infrastructure\OpenRouterCatalog;
use ReflectionProperty;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * Lot 3 : the catalog of models. The catalog of OpenRouter is a file written
 * here, fresh: no test reaches openrouter.ai.
 */
final class AiModelsTest extends HttpTestCase
{
    private UserEntity $admin;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user('root@platform.test');
        $this->admin->setRole(Role::ADMIN);
        $this->em()->flush();

        $dir = (new ReflectionProperty(OpenRouterCatalog::class, 'cacheDir'))->getValue($this->service(OpenRouterCatalog::class));
        $this->file = rtrim($dir, '/') . '/openrouter/catalog.json';
        @mkdir(dirname($this->file), 0775, true);
        $raw = [
            ['id' => 'openai/gpt-test', 'name' => 'OpenAI: GPT Test', 'description' => 'Un modèle de test', 'context_length' => 400000,
                'architecture' => ['input_modalities' => ['text', 'image'], 'output_modalities' => ['text']],
                'pricing' => ['prompt' => '0.0000025', 'completion' => '0.00001'],
                'supported_parameters' => ['tools', 'reasoning'], 'endpoints' => ['/api/v1/chat/completions', '/api/v1/messages'],
                'reasoning' => ['mandatory' => false, 'supported_efforts' => ['low', 'medium', 'high'], 'default_effort' => 'medium']],
            ['id' => 'black-forest/flux-test', 'name' => 'Flux Test', 'context_length' => 0,
                'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['image']],
                'pricing' => ['prompt' => '0', 'completion' => '0', 'image' => '0.04'],
                'supported_parameters' => [], 'endpoints' => ['/api/v1/images']],
            ['id' => 'mistral/embed-test', 'name' => 'Mistral Embed Test', 'context_length' => 8000,
                'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['embeddings']],
                'pricing' => ['prompt' => '0.0000001', 'completion' => '0'], 'supported_parameters' => [], 'endpoints' => ['/api/v1/embeddings']],
        ];
        $models = array_map(static fn(array $m): array => OpenRouterCatalog::facts($m, $m['id'] === 'openai/gpt-test'), $raw);
        file_put_contents($this->file, json_encode(['models' => $models, 'fetched_at' => time()]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function testClaudeIsAlwaysThereAndCannotBeRemoved(): void
    {
        $models = $this->json($this->request('GET', '/admin/api/ai-models', $this->admin))['data'];

        self::assertSame(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-fable-5-2'], array_column($models, 'key'));
        self::assertTrue($models[1]['can_converse']);
        self::assertSame(['low', 'medium', 'high'], $models[1]['efforts']);
        self::assertSame(400, $this->request('DELETE', "/admin/api/ai-models/{$models[0]['id']}", $this->admin)->getStatusCode());
    }

    public function testTheWholeCatalogIsSearchedByWordAndType(): void
    {
        $all = $this->json($this->request('GET', '/admin/api/ai-models/catalog', $this->admin));
        self::assertSame(3, $all['total']);

        $gpt = $this->json($this->request('GET', '/admin/api/ai-models/catalog?q=openai%20gpt', $this->admin))['data'];
        self::assertSame(['openai/gpt-test'], array_column($gpt, 'id'));
        self::assertTrue($gpt[0]['zdr']);
        self::assertTrue($gpt[0]['messages_api']);

        $images = $this->json($this->request('GET', '/admin/api/ai-models/catalog?type=image', $this->admin))['data'];
        self::assertSame(['black-forest/flux-test'], array_column($images, 'id'));
    }

    public function testAModelOfTheCatalogIsAddedThenConfigured(): void
    {
        $added = $this->request('POST', '/admin/api/ai-models', $this->admin, ['id' => 'openai/gpt-test']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $model = $this->json($added);
        self::assertSame(['openrouter', 'llm', true, ['low', 'medium', 'high'], 'medium'], [$model['provider'], $model['type'], $model['can_converse'], $model['efforts'], $model['default_effort']]);

        $saved = $this->request('PATCH', "/admin/api/ai-models/{$model['id']}", $this->admin, [
            'label' => 'GPT',
            'efforts' => ['high', 'max'],
            'default_effort' => 'max',
        ]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(['GPT', ['high'], 'high'], [$this->json($saved)['label'], $this->json($saved)['efforts'], $this->json($saved)['default_effort']], 'An effort the model does not take is dropped.');

        $image = $this->json($this->request('POST', '/admin/api/ai-models', $this->admin, ['id' => 'black-forest/flux-test']));
        self::assertSame(['image', false], [$image['type'], $image['can_converse']]);
        $listed = $this->json($this->request('GET', '/admin/api/ai-models/catalog?q=flux', $this->admin))['data'];
        self::assertSame($image['id'], $listed[0]['added']);

        self::assertSame(400, $this->request('POST', '/admin/api/ai-models', $this->admin, ['id' => 'nobody/unknown'])->getStatusCode());
        self::assertSame(204, $this->request('DELETE', "/admin/api/ai-models/{$image['id']}", $this->admin)->getStatusCode());
    }

    public function testOnlyThePlatformAdministratorReachesTheModels(): void
    {
        $company = $this->company('models');
        foreach ([$company->owner, $company->creator] as $user) {
            self::assertContains($this->request('GET', '/admin/api/ai-models', $user)->getStatusCode(), [401, 403, 404]);
            self::assertContains($this->request('POST', '/admin/api/ai-models', $user, ['id' => 'openai/gpt-test'])->getStatusCode(), [401, 403, 404]);
        }
    }
}

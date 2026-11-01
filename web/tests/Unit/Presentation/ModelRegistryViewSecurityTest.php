<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Admin\LlmServerView;
use Presentation\Response\ViewResponse;
use Presentation\Security\ModelRegistrySecretPolicy;
use Shared\Infrastructure\Services\ModelRegistry;

final class ModelRegistryViewSecurityTest extends TestCase
{
    public function testLlmViewDataNeverContainsRegistrySecrets(): void
    {
        $id = '0190d135-5d3f-72ad-b3af-fefdd4c70a01';
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => $id,
            'name' => 'Private provider',
            'custom' => true,
            'server' => 'https://view-user:view-password@provider.example/v1',
            'api_key' => 'view-api-secret',
            'headers' => [[
                'key' => 'Authorization',
                'value' => 'Bearer view-header-secret',
            ]],
            'models' => [],
        ]]);

        $handler = new LlmServerView(
            $registry,
            new ModelRegistrySecretPolicy()
        );
        $response = $handler->handle(
            (new ServerRequest())->withAttribute('id', $id)
        );

        self::assertInstanceOf(ViewResponse::class, $response);
        $data = $response->getData();
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $data['llm']['api_key'] ?? null
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $data['llm']['headers'][0]['value'] ?? null
        );
        self::assertSame('', $data['llm']['server'] ?? null);

        $serialized = json_encode($data, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('view-api-secret', $serialized);
        self::assertStringNotContainsString('view-header-secret', $serialized);
        self::assertStringNotContainsString('view-user', $serialized);
        self::assertStringNotContainsString('view-password', $serialized);
    }
}

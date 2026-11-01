<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Admin\Api\Options\LlmConfigApi;
use Presentation\Security\ModelRegistrySecretPolicy;
use Shared\Infrastructure\Services\ModelRegistry;

final class LlmConfigApiSecretPreservationTest extends TestCase
{
    public function testItRestoresRegistrySecretsBeforeSaving(): void
    {
        $id = '0190d135-5d3f-72ad-b3af-fefdd4c70a01';
        $directory = [[
            'key' => $id,
            'name' => 'Private provider',
            'custom' => true,
            'allowed_custom_types' => ['llm'],
            'server' => 'https://provider.example/v1',
            'api_key' => 'current-api-secret',
            'headers' => [
                [
                    'key' => 'Authorization',
                    'value' => 'Bearer current-auth-secret',
                ],
                [
                    'key' => 'Content-Type',
                    'value' => 'application/json',
                ],
            ],
            'models' => [],
        ]];

        $savedDirectory = null;
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn($directory);
        $registry
            ->expects(self::once())
            ->method('offsetSet')
            ->with(
                'directory',
                self::callback(function (array $saved) use (&$savedDirectory): bool {
                    $savedDirectory = $saved;
                    return true;
                })
            );
        $registry->expects(self::once())->method('save');

        $handler = new LlmConfigApi(
            $registry,
            new ModelRegistrySecretPolicy()
        );
        $response = $handler->handle(
            (new ServerRequest())
                ->withAttribute('id', $id)
                ->withParsedBody([
                    'name' => 'Private provider',
                    'server' => 'https://provider.example/v1',
                    'api_key' => OptionSecretPolicy::SENTINEL,
                    'headers' => [
                        [
                            'key' => 'authorization',
                            'value' => OptionSecretPolicy::SENTINEL,
                        ],
                        [
                            'key' => 'Content-Type',
                            'value' => OptionSecretPolicy::SENTINEL,
                        ],
                    ],
                ])
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertIsArray($savedDirectory);
        self::assertSame(
            'current-api-secret',
            $savedDirectory[0]['api_key'] ?? null
        );
        self::assertSame(
            'Bearer current-auth-secret',
            $savedDirectory[0]['headers'][0]['value'] ?? null
        );
        self::assertSame(
            'application/json',
            $savedDirectory[0]['headers'][1]['value'] ?? null
        );
        self::assertStringNotContainsString(
            OptionSecretPolicy::SENTINEL,
            json_encode($savedDirectory, JSON_THROW_ON_ERROR)
        );
    }

    public function testItRejectsStaleHeaderSentinelWithoutSaving(): void
    {
        $id = '0190d135-5d3f-72ad-b3af-fefdd4c70a01';
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => $id,
            'name' => 'Private provider',
            'custom' => true,
            'server' => 'https://provider.example/v1',
            'headers' => [],
            'models' => [],
        ]]);
        $registry->expects(self::never())->method('offsetSet');
        $registry->expects(self::never())->method('save');

        $handler = new LlmConfigApi(
            $registry,
            new ModelRegistrySecretPolicy()
        );

        try {
            $handler->handle(
                (new ServerRequest())
                    ->withAttribute('id', $id)
                    ->withParsedBody([
                        'name' => 'Private provider',
                        'server' => 'https://provider.example/v1',
                        'headers' => [[
                            'key' => 'Authorization',
                            'value' => OptionSecretPolicy::SENTINEL,
                        ]],
                    ])
            );
            self::fail('A stale secret sentinel was accepted.');
        } catch (UnprocessableEntityException $exception) {
            self::assertSame(
                'Invalid model registry configuration.',
                $exception->getMessage(),
            );
            self::assertStringNotContainsString(
                'Authorization',
                $exception->getMessage(),
            );
        }
    }

    /** @dataProvider unsafeServerUrlProvider */
    public function testItRejectsUnsafeServerUrlWithoutSaving(
        string $server
    ): void {
        $id = '0190d135-5d3f-72ad-b3af-fefdd4c70a01';
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => $id,
            'name' => 'Private provider',
            'custom' => true,
            'server' => 'https://provider.example/v1',
            'headers' => [],
            'models' => [],
        ]]);
        $registry->expects(self::never())->method('offsetSet');
        $registry->expects(self::never())->method('save');

        $handler = new LlmConfigApi(
            $registry,
            new ModelRegistrySecretPolicy()
        );

        $this->expectException(UnprocessableEntityException::class);

        $handler->handle(
            (new ServerRequest())
                ->withAttribute('id', $id)
                ->withParsedBody([
                    'name' => 'Private provider',
                    'server' => $server,
                    'headers' => [],
                ])
        );
    }

    /** @return iterable<string,array{string}> */
    public static function unsafeServerUrlProvider(): iterable
    {
        yield 'embedded userinfo' => [
            'https://registry-user:registry-password@provider.example/v1',
        ];
        yield 'disallowed scheme' => ['javascript:alert(1)'];
        yield 'literal control characters' => [
            "https://provider.example/v1\r\nX-Injected: true",
        ];
        yield 'encoded control characters' => [
            'https://provider.example/v1%0d%0aX-Injected:true',
        ];
        yield 'query string' => [
            'https://provider.example/v1?api_key=must-not-be-rendered',
        ];
        yield 'fragment' => [
            'https://provider.example/v1#private-fragment',
        ];
    }
}

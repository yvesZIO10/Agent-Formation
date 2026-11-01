<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use InvalidArgumentException;
use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;
use Presentation\Security\ModelRegistrySecretPolicy;

final class ModelRegistrySecretPolicyTest extends TestCase
{
    public function testItMasksApiKeyAndEveryCustomHeaderValueInViewConfig(): void
    {
        $policy = new ModelRegistrySecretPolicy();
        $safe = $policy->maskConfig([
            'model' => [
                'registry' => [
                    'directory' => [[
                        'key' => 'custom-provider',
                        'server' => 'https://provider.example/v1',
                        'api_key' => 'registry-api-secret',
                        'headers' => [
                            [
                                'key' => 'Authorization',
                                'value' => 'Bearer registry-auth-secret',
                            ],
                            [
                                'key' => 'X-Goog-Api-Key',
                                'value' => 'google-header-secret',
                            ],
                            [
                                'key' => 'Content-Type',
                                'value' => 'application/json',
                            ],
                            [
                                'key' => 'X-Request-Id',
                                'value' => 'public-trace-id',
                            ],
                        ],
                    ]],
                ],
            ],
        ]);

        $service = $safe['model']['registry']['directory'][0];
        self::assertSame('https://provider.example/v1', $service['server']);
        self::assertSame(OptionSecretPolicy::SENTINEL, $service['api_key']);
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $service['headers'][0]['value']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $service['headers'][1]['value']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $service['headers'][2]['value']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $service['headers'][3]['value']
        );

        $serialized = json_encode($safe, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('registry-api-secret', $serialized);
        self::assertStringNotContainsString('registry-auth-secret', $serialized);
        self::assertStringNotContainsString('google-header-secret', $serialized);
        self::assertStringNotContainsString('application/json', $serialized);
        self::assertStringNotContainsString('public-trace-id', $serialized);
    }

    public function testItRestoresSentinelsFromCurrentRegistryService(): void
    {
        $policy = new ModelRegistrySecretPolicy();
        $restored = $policy->preserveSubmission(
            [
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
                    [
                        'key' => 'X-Api-Key',
                        'value' => 'new-header-secret',
                    ],
                ],
            ],
            [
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
            ]
        );

        self::assertSame('current-api-secret', $restored['api_key']);
        self::assertSame('https://provider.example/v1', $restored['server']);
        self::assertSame(
            'Bearer current-auth-secret',
            $restored['headers'][0]['value']
        );
        self::assertSame('application/json', $restored['headers'][1]['value']);
        self::assertSame('new-header-secret', $restored['headers'][2]['value']);
    }

    public function testItRejectsSentinelWithoutMatchingCurrentHeader(): void
    {
        $policy = new ModelRegistrySecretPolicy();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'No unambiguous configured secret exists for header X-Request-Id.'
        );

        $policy->preserveSubmission(
            [
                'server' => 'https://provider.example/v1',
                'headers' => [[
                    'key' => 'X-Request-Id',
                    'value' => OptionSecretPolicy::SENTINEL,
                ]],
            ],
            [
                'server' => 'https://provider.example/v1',
                'headers' => [[
                    'key' => 'X-Other-Header',
                    'value' => 'different-value',
                ]],
            ]
        );
    }

    public function testItRejectsAmbiguousDuplicateSensitiveHeaders(): void
    {
        $policy = new ModelRegistrySecretPolicy();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No unambiguous configured secret');

        $policy->preserveSubmission(
            [
                'server' => 'https://provider.example/v1',
                'headers' => [[
                    'key' => 'Authorization',
                    'value' => OptionSecretPolicy::SENTINEL,
                ]],
            ],
            [
                'server' => 'https://provider.example/v1',
                'headers' => [
                    ['key' => 'Authorization', 'value' => 'first-secret'],
                    ['key' => 'authorization', 'value' => 'second-secret'],
                ],
            ]
        );
    }

    public function testItAcceptsHttpAndHttpsServerUrlsWithoutUserInfo(): void
    {
        $policy = new ModelRegistrySecretPolicy();

        self::assertSame(
            'https://provider.example/v1',
            $policy->validateServerUrl('https://provider.example/v1')
        );
        self::assertSame(
            'http://localhost:11434',
            $policy->validateServerUrl('http://localhost:11434')
        );
    }

    public function testItRejectsSecretReuseAcrossOrigins(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('different model registry origin');

        (new ModelRegistrySecretPolicy())->preserveSubmission(
            [
                'server' => 'https://attacker.example/v1',
                'api_key' => OptionSecretPolicy::SENTINEL,
                'headers' => [],
            ],
            [
                'server' => 'https://provider.example/v1',
                'api_key' => 'current-api-secret',
                'headers' => [],
            ],
        );
    }

    /** @dataProvider insecureSecretTransportProvider */
    public function testItRejectsSecretsOverPlaintextHttp(array $submitted): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('require HTTPS');

        (new ModelRegistrySecretPolicy())->preserveSubmission(
            $submitted,
            null,
        );
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function insecureSecretTransportProvider(): iterable
    {
        yield 'api key' => [[
            'server' => 'http://provider.example/v1',
            'api_key' => 'plaintext-api-secret',
            'headers' => [],
        ]];
        yield 'custom header' => [[
            'server' => 'http://provider.example/v1',
            'headers' => [[
                'key' => 'Authorization',
                'value' => 'Bearer plaintext-header-secret',
            ]],
        ]];
    }

    /** @dataProvider unsafeServerUrlProvider */
    public function testItRedactsUnsafeServerUrlsFromViewData(
        string $server,
        string $_expectedMessage
    ): void {
        $safe = (new ModelRegistrySecretPolicy())->maskService([
            'key' => 'custom-provider',
            'server' => $server,
        ]);

        self::assertSame('', $safe['server']);
        self::assertStringNotContainsString(
            $server,
            json_encode($safe, JSON_THROW_ON_ERROR)
        );
    }

    /** @dataProvider unsafeServerUrlProvider */
    public function testItRejectsUnsafeServerUrls(
        string $server,
        string $expectedMessage
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new ModelRegistrySecretPolicy())->validateServerUrl($server);
    }

    /** @return iterable<string,array{string,string}> */
    public static function unsafeServerUrlProvider(): iterable
    {
        yield 'embedded userinfo' => [
            'https://registry-user:registry-password@provider.example/v1',
            'must not contain embedded credentials',
        ];
        yield 'disallowed scheme' => [
            'file:///etc/passwd',
            'scheme is not allowed',
        ];
        yield 'literal control characters' => [
            "https://provider.example/v1\r\nX-Injected: true",
            'contains control characters',
        ];
        yield 'encoded control characters' => [
            'https://provider.example/v1%0d%0aX-Injected:true',
            'contains control characters',
        ];
        yield 'query secret' => [
            'https://provider.example/v1?api_key=secret',
            'must not contain a query or fragment',
        ];
        yield 'fragment' => [
            'https://provider.example/v1#secret',
            'must not contain a query or fragment',
        ];
    }
}

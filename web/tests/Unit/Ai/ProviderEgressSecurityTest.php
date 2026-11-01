<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Aimlapi\Client as AimlapiClient;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper as FalAiHelper;
use Ai\Infrastructure\Services\FalAi\ImageWebhookProcessor;
use Ai\Infrastructure\Services\FalAi\VideoWebhookProcessor;
use Ai\Infrastructure\Services\Luma\Client as LumaClient;
use Ai\Infrastructure\Services\OpenAi\Client as OpenAiClient;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMetadataPolicy;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Ai\Infrastructure\Services\StabilityAi\Client as StabilityAiClient;
use Ai\Infrastructure\Services\xAi\Client as XAiClient;
use InvalidArgumentException;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ProviderEgressSecurityTest extends TestCase
{
    public function testFalClientRejectsArbitraryAbsoluteUrlBeforeSending(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('sendRequest');
        $client = $this->falClient($transport);

        $this->expectException(InvalidArgumentException::class);
        $client->sendRequest('GET', 'https://attacker.example/collect');
    }

    public function testLumaClientRejectsArbitraryAbsoluteUrlBeforeSending(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('sendRequest');
        $client = new LumaClient(
            $transport,
            new RequestFactory(),
            new StreamFactory(),
            'luma-secret',
        );

        $this->expectException(InvalidArgumentException::class);
        $client->sendRequest('GET', 'https://attacker.example/collect');
    }

    /** @dataProvider authenticatedProviderClients */
    public function testAuthenticatedProviderClientsRejectAbsoluteUrls(
        string $clientName,
    ): void {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('sendRequest');
        $client = $this->authenticatedClient($clientName, $transport);

        $this->expectException(InvalidArgumentException::class);
        $client->sendRequest('GET', 'https://attacker.example/collect');
    }

    /** @dataProvider authenticatedProviderClients */
    public function testAuthenticatedProviderClientsProtectCredentialHeaders(
        string $clientName,
    ): void {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('sendRequest');
        $client = $this->authenticatedClient($clientName, $transport);

        $this->expectException(InvalidArgumentException::class);
        if ($client instanceof AimlapiClient) {
            $client->sendRequest('GET', '/v1/models', [], [
                'aUtHoRiZaTiOn' => 'Bearer attacker',
            ]);
            return;
        }
        $client->sendRequest('GET', '/v1/models', [], [], [
            'aUtHoRiZaTiOn' => 'Bearer attacker',
        ]);
    }

    public function testAuthenticatedProviderPolicyProtectsHostHeader(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('sendRequest');

        $this->expectException(InvalidArgumentException::class);
        $this->authenticatedClient('xai', $transport)->sendRequest(
            'GET',
            '/v1/models',
            [],
            [],
            ['Host' => 'attacker.example'],
        );
    }

    /** @dataProvider ambiguousProviderPaths */
    public function testAuthenticatedProviderPolicyRejectsAmbiguousPaths(
        string $path,
    ): void {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('sendRequest');

        $this->expectException(InvalidArgumentException::class);
        $this->authenticatedClient('openai', $transport)
            ->sendRequest('GET', $path);
    }

    /** @return iterable<string,array{string}> */
    public static function ambiguousProviderPaths(): iterable
    {
        yield 'protocol relative' => ['//attacker.example/collect'];
        yield 'backslash' => ['\\attacker.example\collect'];
        yield 'path traversal' => ['/v1/../collect'];
        yield 'encoded traversal' => ['/v1/%2e%2e/collect'];
        yield 'double encoded traversal' => ['/v1/%252e%252e/collect'];
        yield 'fragment' => ['/v1/models#https://attacker.example'];
    }

    /** @return iterable<string,array{string}> */
    public static function authenticatedProviderClients(): iterable
    {
        yield 'xAI' => ['xai'];
        yield 'AIMLAPI' => ['aimlapi'];
        yield 'Stability AI' => ['stabilityai'];
        yield 'OpenAI' => ['openai'];
    }

    public function testXaiCredentialIsSentOnlyToFixedApiOrigin(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport
            ->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(static function (RequestInterface $request): bool {
                return $request->getUri()->getScheme() === 'https'
                    && $request->getUri()->getHost() === 'api.x.ai'
                    && $request->getUri()->getPath() === '/v1/models'
                    && $request->getHeaderLine('Authorization')
                        === 'Bearer xai-secret';
            }))
            ->willReturn(new Response());

        $this->authenticatedClient('xai', $transport)
            ->sendRequest('GET', '/v1/models');
    }

    public function testFalQueueUrlAllowsOnlyExactProviderOrigin(): void
    {
        $client = $this->falClient($this->createMock(ClientInterface::class));

        self::assertSame(
            '/fal-ai/model/requests/id?logs=1',
            $client->queuePath(
                'https://queue.fal.run/fal-ai/model/requests/id?logs=1',
            ),
        );

        foreach (
            [
            'https://queue.fal.run.attacker.example/steal',
            'https://attacker.example/steal',
            'http://queue.fal.run/steal',
            'https://user:pass@queue.fal.run/steal',
            'https://queue.fal.run:444/steal',
            ] as $url
        ) {
            try {
                $client->queuePath($url);
                self::fail('Expected queue URL to be rejected: ' . $url);
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testFalCredentialIsSentOnlyToFixedQueueOrigin(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport
            ->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(function (RequestInterface $request): bool {
                return $request->getUri()->getHost() === 'queue.fal.run'
                    && $request->getUri()->getPath() === '/fal-ai/model'
                    && $request->getHeaderLine('Authorization') === 'Key fal-secret';
            }))
            ->willReturn(new Response());

        $this->falClient($transport)->sendRequest('GET', '/fal-ai/model');
    }

    public function testFalSynchronousRequestUsesOnlyFixedFalRunOrigin(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport
            ->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(function (RequestInterface $request): bool {
                return $request->getUri()->getScheme() === 'https'
                    && $request->getUri()->getHost() === 'fal.run'
                    && $request->getUri()->getPath()
                        === '/fal-ai/kling-video/create-voice'
                    && $request->getHeaderLine('Authorization') === 'Key fal-secret';
            }))
            ->willReturn(new Response());

        $this->falClient($transport)->sendSynchronousRequest(
            'POST',
            '/fal-ai/kling-video/create-voice',
        );
    }

    public function testFalSynchronousRequestRejectsAbsoluteUrl(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('sendRequest');

        $this->expectException(InvalidArgumentException::class);
        $this->falClient($transport)->sendSynchronousRequest(
            'POST',
            'https://attacker.example/collect',
        );
    }

    public function testCredentialFreeFetcherPinsDnsAndSendsNoAuthorization(): void
    {
        $seenOptions = null;
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$seenOptions): MockResponse {
            $seenOptions = $options;
            return new MockResponse(self::pngBytes(), [
                'response_headers' => ['content-type: image/png'],
            ]);
        });

        $response = $this->mediaFetcher($client)->fetchFalImage(
            'https://v3.fal.media/files/output.png',
        );

        self::assertSame(self::pngBytes(), $response->body);
        self::assertSame(
            '93.184.216.34',
            $seenOptions['resolve']['v3.fal.media'] ?? null,
        );
        foreach (array_keys($seenOptions['headers'] ?? []) as $header) {
            self::assertNotSame('authorization', strtolower((string) $header));
        }
    }

    public function testProviderTransferDurationScalesWithMediaSize(): void
    {
        $durations = [];
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$durations): MockResponse {
            $durations[$url] = $options['max_duration'] ?? null;

            if (str_ends_with($url, '.wav')) {
                return new MockResponse(self::wavBytes(), [
                    'response_headers' => ['content-type: audio/wav'],
                ]);
            }

            if (str_ends_with($url, '.mp4')) {
                return new MockResponse(self::mp4Bytes(), [
                    'response_headers' => ['content-type: video/mp4'],
                ]);
            }

            return new MockResponse(self::pngBytes(), [
                'response_headers' => ['content-type: image/png'],
            ]);
        });

        $fetcher = $this->mediaFetcher($client);
        $fetcher->fetchFalImage('https://fal.media/output.png');
        $fetcher->fetchFalAudio('https://fal.media/output.wav');
        $fetcher->fetchFalVideo('https://fal.media/output.mp4');

        // 64 MB for an upscaled image (a43ee487): 30 s to start, then 256 KB/s.
        self::assertSame(286.0, $durations['https://fal.media/output.png']);
        self::assertSame(430.0, $durations['https://fal.media/output.wav']);
        self::assertSame(542.0, $durations['https://fal.media/output.mp4']);
    }

    public function testXaiImageFetchPinsDnsAgainstRebindingAndSendsNoCredential(): void
    {
        $seenOptions = null;
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$seenOptions): MockResponse {
            $seenOptions = $options;
            return new MockResponse(self::pngBytes(), [
                'response_headers' => ['content-type: image/png'],
            ]);
        });

        $response = $this->mediaFetcher($client)->fetchXaiImage(
            'https://imgen.x.ai/generated/output.png',
        );

        self::assertSame(self::pngBytes(), $response->body);
        self::assertSame(
            '93.184.216.34',
            $seenOptions['resolve']['imgen.x.ai'] ?? null,
        );
        foreach (array_keys($seenOptions['headers'] ?? []) as $header) {
            self::assertNotSame('authorization', strtolower((string) $header));
        }
    }

    public function testAimlapiAudioFetchIsCredentialFreeAndStrictlyAllowlisted(): void
    {
        $seenOptions = null;
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$seenOptions): MockResponse {
            $seenOptions = $options;
            return new MockResponse(self::wavBytes(), [
                'response_headers' => ['content-type: audio/wav'],
            ]);
        });

        $response = $this->mediaFetcher($client)->fetchAimlapiAudio(
            'https://cdn.aimlapi.com/generations/output.wav',
        );

        self::assertSame(self::wavBytes(), $response->body);
        foreach (array_keys($seenOptions['headers'] ?? []) as $header) {
            self::assertNotSame('authorization', strtolower((string) $header));
        }
    }

    /** @dataProvider rejectedNewProviderAssetUrls */
    public function testNewProviderFetchersRejectUntrustedHosts(
        string $provider,
        string $url,
    ): void {
        $client = new MockHttpClient(new MockResponse(self::pngBytes(), [
            'response_headers' => ['content-type: image/png'],
        ]));
        $fetcher = $this->mediaFetcher($client);

        $this->expectException(ApiException::class);
        $provider === 'xai'
            ? $fetcher->fetchXaiImage($url)
            : $fetcher->fetchAimlapiImage($url);
    }

    /** @return iterable<string,array{string,string}> */
    public static function rejectedNewProviderAssetUrls(): iterable
    {
        yield 'xAI suffix confusion' => [
            'xai',
            'https://imgen.x.ai.attacker.example/output.png',
        ];
        yield 'xAI undocumented sibling' => [
            'xai',
            'https://api.x.ai/output.png',
        ];
        yield 'AIMLAPI suffix confusion' => [
            'aimlapi',
            'https://cdn.aimlapi.com.attacker.example/output.png',
        ];
        yield 'AIMLAPI API origin is not a media CDN' => [
            'aimlapi',
            'https://api.aimlapi.com/output.png',
        ];
    }

    /** @dataProvider privateDnsProviderUrls */
    public function testProviderFetchersRejectPrivateDnsBeforeTransport(
        string $provider,
        string $url,
    ): void {
        $client = new MockHttpClient();
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['127.0.0.1'];
            }
        };

        $this->expectException(ApiException::class);
        $fetcher = $this->mediaFetcher($client, $resolver);
        $provider === 'xai'
            ? $fetcher->fetchXaiImage($url)
            : $fetcher->fetchAimlapiAudio($url);
    }

    /** @return iterable<string,array{string,string}> */
    public static function privateDnsProviderUrls(): iterable
    {
        yield 'xAI image CDN' => [
            'xai',
            'https://imgen.x.ai/generated/output.png',
        ];
        yield 'AIMLAPI media CDN' => [
            'aimlapi',
            'https://cdn.aimlapi.com/generations/output.wav',
        ];
    }

    /** @dataProvider rejectedAssetUrls */
    public function testProviderFetcherRejectsUnsafeAssetUrls(string $url): void
    {
        $client = new MockHttpClient(static fn(): MockResponse => new MockResponse(
            'x',
            ['response_headers' => ['content-type: image/png']],
        ));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage($url);
    }

    /** @return iterable<string,array{string}> */
    public static function rejectedAssetUrls(): iterable
    {
        yield 'attacker host' => ['https://attacker.example/output.png'];
        yield 'suffix confusion' => ['https://fal.media.attacker.example/output.png'];
        yield 'loopback' => ['https://127.0.0.1/output.png'];
        yield 'RFC1918' => ['https://10.0.0.1/output.png'];
        yield 'link local' => ['https://169.254.169.254/output.png'];
        yield 'IPv6 loopback' => ['https://[::1]/output.png'];
        yield 'plain HTTP' => ['http://fal.media/output.png'];
        yield 'non-TLS port' => ['https://fal.media:80/output.png'];
        yield 'URL credentials' => ['https://user:pass@fal.media/output.png'];
    }

    public function testProviderFetcherRevalidatesRedirectHost(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 302,
                'response_headers' => [
                    'location: https://attacker.example/output.png',
                ],
            ]),
        ]);

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/start',
        );
    }

    /** @dataProvider insecureProviderRedirects */
    public function testProviderFetcherRequiresHttpsOnEveryRedirect(
        string $location,
    ): void {
        $client = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['location: ' . $location],
            ]),
        ]);

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/start',
        );
    }

    /** @return iterable<string,array{string}> */
    public static function insecureProviderRedirects(): iterable
    {
        yield 'HTTP downgrade' => ['http://fal.media/output.png'];
        yield 'non-default TLS port' => ['https://fal.media:80/output.png'];
    }

    public function testProviderFetcherRejectsUnexpectedMime(): void
    {
        $client = new MockHttpClient(new MockResponse('<html>not image</html>', [
            'response_headers' => ['content-type: text/html'],
        ]));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.png',
        );
    }

    public function testProviderFetcherRejectsHeaderAndImageByteMismatch(): void
    {
        $client = new MockHttpClient(new MockResponse(self::pngBytes(), [
            'response_headers' => ['content-type: image/jpeg'],
        ]));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.jpg',
        );
    }

    public function testProviderFetcherRejectsImagePolyglotBytes(): void
    {
        $client = new MockHttpClient(new MockResponse(
            self::pngBytes() . '<?php echo 1;',
            ['response_headers' => ['content-type: image/png']],
        ));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.png',
        );
    }

    public function testProviderFetcherAcceptsPassivePngTextMetadata(): void
    {
        $png = self::pngWithActiveLookingMetadata();
        $client = new MockHttpClient(new MockResponse($png, [
            'response_headers' => ['content-type: image/png'],
        ]));

        $response = $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.png',
        );

        self::assertSame($png, $response->body);
        self::assertSame('image/png', $response->contentType);
    }

    public function testProviderFetcherRejectsActiveSvgContent(): void
    {
        $client = new MockHttpClient(new MockResponse(
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            ['response_headers' => ['content-type: image/svg+xml']],
        ));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.svg',
        );
    }

    public function testProviderFetcherAcceptsAndSanitizesPassiveSvgContent(): void
    {
        $client = new MockHttpClient(new MockResponse(
            '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360">'
            . '<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs>'
            . '<rect width="640" height="360" fill="url(#g)"/>'
            . '</svg>',
            ['response_headers' => ['content-type: image/svg+xml']],
        ));

        $response = $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.svg',
        );

        self::assertSame('image/svg+xml', $response->contentType);
        self::assertStringStartsWith('<svg', $response->body);
        self::assertStringContainsString('fill="url(#g)"', $response->body);
    }

    public function testProviderFetcherRejectsSvgExternalResourceReferences(): void
    {
        $client = new MockHttpClient(new MockResponse(
            '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360">'
            . '<image href="https://attacker.example/pixel.png"/>'
            . '</svg>',
            ['response_headers' => ['content-type: image/svg+xml']],
        ));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.svg',
        );
    }

    public function testProviderFetcherRejectsDeclaredOversizedResponse(): void
    {
        $client = new MockHttpClient(new MockResponse('', [
            'response_headers' => [
                'content-type: image/png',
                'content-length: ' . (26 * 1024 * 1024),
            ],
        ]));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.png',
        );
    }

    public function testProviderFetcherRejectsStreamingTimeout(): void
    {
        $body = (static function (): \Generator {
            yield '';
        })();
        $client = new MockHttpClient(new MockResponse($body, [
            'response_headers' => ['content-type: image/png'],
        ]));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalImage(
            'https://fal.media/output.png',
        );
    }

    public function testAllowsDocumentedLumaCdnHost(): void
    {
        $client = new MockHttpClient(new MockResponse(self::pngBytes(), [
            'response_headers' => ['content-type: image/png'],
        ]));

        $response = $this->mediaFetcher($client)->fetchLumaImage(
            'https://storage.cdn-luma.com/dream_machine/output.png',
        );

        self::assertSame(self::pngBytes(), $response->body);
    }

    public function testProviderVideoTypeComesFromValidatedBytes(): void
    {
        $client = new MockHttpClient(new MockResponse(self::mp4Bytes(), [
            'response_headers' => ['content-type: video/mp4'],
        ]));

        $response = $this->mediaFetcher($client)->fetchFalVideo(
            'https://fal.media/output.mp4',
        );

        self::assertSame('video/mp4', $response->contentType);
    }

    public function testProviderFetcherRejectsSpoofedVideoMime(): void
    {
        $client = new MockHttpClient(new MockResponse('<html>not video</html>', [
            'response_headers' => ['content-type: video/mp4'],
        ]));

        $this->expectException(ApiException::class);
        $this->mediaFetcher($client)->fetchFalVideo(
            'https://fal.media/output.mp4',
        );
    }

    public function testProviderFetcherIsFailClosedByDefault(): void
    {
        $client = new MockHttpClient(new MockResponse('image', [
            'response_headers' => ['content-type: image/png'],
        ]));
        $fetcher = new ProviderMediaFetcher(new PublicHttpFetcher(
            $client,
            new WebResearchUrlGuard($this->resolver()),
        ));

        $this->expectException(ApiException::class);
        $fetcher->fetchFalImage('https://fal.media/output.png');
    }

    public function testFalWebhookCallbackRequiresAValidHttpsSiteDomain(): void
    {
        $image = new ImageEntity(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('fal-ai/test'),
        );

        self::assertNull((new FalAiHelper('example.test', '0', true))
            ->getCallBackUrl($image));
        self::assertNull((new FalAiHelper('example.test/path', '1', true))
            ->getCallBackUrl($image));
        self::assertSame(
            'https://example.test/webhooks/falai/' . $image->getId()->getValue(),
            (new FalAiHelper('example.test', '1', true))->getCallBackUrl($image),
        );
    }

    /** @dataProvider reservedMetadataKeys */
    public function testProviderMetadataIsReserved(string $key): void
    {
        self::assertTrue((new ProviderMetadataPolicy())->isReserved($key));
    }

    /** @return iterable<string,array{string}> */
    public static function reservedMetadataKeys(): iterable
    {
        yield 'falai status' => ['falai_status_url'];
        yield 'falai response' => ['FALAI_RESPONSE_URL'];
        yield 'luma id' => ['luma_id'];
        yield 'provider output' => ['provider_output_url'];
        yield 'reserved credit' => ['reserved_credit'];
        yield 'generation stopped' => ['generation_stopped'];
        yield 'failure reason' => ['failure_reason'];
        yield 'gateway request id' => ['gateway_request_id'];
        yield 'request id' => ['request_id'];
        yield 'future request id' => ['future_request_id'];
        yield 'vendor generation id' => ['vendor_generation_id'];
    }

    public function testBenignMetadataRemainsEditable(): void
    {
        self::assertFalse((new ProviderMetadataPolicy())->isReserved('caption'));
    }

    public function testInlineFalImageIsValidatedFromItsBytes(): void
    {
        $method = new ReflectionMethod(
            ImageWebhookProcessor::class,
            'decodeInlineImage',
        );
        $method->setAccessible(true);
        $processor = (new ReflectionClass(ImageWebhookProcessor::class))
            ->newInstanceWithoutConstructor();

        [$contents, $contentType] = $method->invoke(
            $processor,
            'data:image/png;base64,' . base64_encode(self::pngBytes()),
        );

        self::assertSame(self::pngBytes(), $contents);
        self::assertSame('image/png', $contentType);
    }

    public function testInlineFalImageRejectsDeclaredMimeMismatch(): void
    {
        $method = new ReflectionMethod(
            ImageWebhookProcessor::class,
            'decodeInlineImage',
        );
        $method->setAccessible(true);
        $processor = (new ReflectionClass(ImageWebhookProcessor::class))
            ->newInstanceWithoutConstructor();

        $this->expectException(ApiException::class);
        $method->invoke(
            $processor,
            'data:image/jpeg;base64,' . base64_encode(self::pngBytes()),
        );
    }

    public function testInlineFalVideoIsValidatedFromItsBytes(): void
    {
        $method = new ReflectionMethod(
            VideoWebhookProcessor::class,
            'decodeInlineVideo',
        );
        $method->setAccessible(true);
        $processor = (new ReflectionClass(VideoWebhookProcessor::class))
            ->newInstanceWithoutConstructor();

        [$contents, $contentType] = $method->invoke(
            $processor,
            'data:video/mp4;base64,' . base64_encode(self::mp4Bytes()),
        );

        self::assertSame(self::mp4Bytes(), $contents);
        self::assertSame('video/mp4', $contentType);
    }

    public function testInlineFalVideoRejectsMalformedBytes(): void
    {
        $method = new ReflectionMethod(
            VideoWebhookProcessor::class,
            'decodeInlineVideo',
        );
        $method->setAccessible(true);
        $processor = (new ReflectionClass(VideoWebhookProcessor::class))
            ->newInstanceWithoutConstructor();

        $this->expectException(ApiException::class);
        $method->invoke(
            $processor,
            'data:video/mp4;base64,' . base64_encode('not-a-video'),
        );
    }

    public function testProviderResponseReaderRejectsOversizedDeclaredBody(): void
    {
        $response = (new Response())->withHeader(
            'Content-Length',
            (string) (ProviderResponseReader::MAX_CONTROL_BYTES + 1),
        );

        $this->expectException(ApiException::class);
        ProviderResponseReader::read($response);
    }

    public function testProviderResponseReaderEnforcesStreamingLimit(): void
    {
        $response = new Response();
        $response->getBody()->write('123456');
        $response->getBody()->rewind();

        $this->expectException(ApiException::class);
        ProviderResponseReader::read($response, 5);
    }

    public function testProviderResponseReaderAcceptsTerminalEofRead(): void
    {
        $reads = 0;
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturnCallback(
            static function () use (&$reads): bool {
                return $reads >= 2;
            }
        );
        $stream->method('read')->willReturnCallback(
            static function () use (&$reads): string {
                $reads++;

                return $reads === 1 ? '{"request_id":"safe"}' : '';
            }
        );

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getHeaderLine')->willReturn('');
        $response->method('getBody')->willReturn($stream);

        self::assertSame(
            '{"request_id":"safe"}',
            ProviderResponseReader::read($response)
        );
    }

    public function testProviderResponseReaderStillRejectsStalledStreams(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willReturn('');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getHeaderLine')->willReturn('');
        $response->method('getBody')->willReturn($stream);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('could not be read safely');
        ProviderResponseReader::read($response);
    }

    private function falClient(ClientInterface $transport): FalAiClient
    {
        return new FalAiClient(
            $transport,
            new RequestFactory(),
            new StreamFactory(),
            'fal-secret',
        );
    }

    private function authenticatedClient(
        string $name,
        ClientInterface $transport,
    ): XAiClient|AimlapiClient|StabilityAiClient|OpenAiClient {
        return match ($name) {
            'xai' => new XAiClient(
                $transport,
                new RequestFactory(),
                new StreamFactory(),
                new AuthenticatedProviderRequestPolicy(),
                'xai-secret',
            ),
            'aimlapi' => new AimlapiClient(
                $transport,
                new RequestFactory(),
                new StreamFactory(),
                new AuthenticatedProviderRequestPolicy(),
                'aimlapi-secret',
            ),
            'openai' => new OpenAiClient(
                $transport,
                new RequestFactory(),
                new StreamFactory(),
                new AuthenticatedProviderRequestPolicy(),
                'openai-secret',
            ),
            default => new StabilityAiClient(
                $transport,
                new RequestFactory(),
                new StreamFactory(),
                new AuthenticatedProviderRequestPolicy(),
                '1.0.0',
                'stability-secret',
            ),
        };
    }

    private function mediaFetcher(
        MockHttpClient $client,
        ?DnsResolverInterface $resolver = null,
    ): ProviderMediaFetcher {
        return new ProviderMediaFetcher(
            new PublicHttpFetcher(
                $client,
                new WebResearchUrlGuard($resolver ?? $this->resolver()),
            ),
            true,
        );
    }

    private function resolver(): DnsResolverInterface
    {
        return new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
    }

    private static function pngBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
    }

    private static function pngWithActiveLookingMetadata(): string
    {
        $png = self::pngBytes();
        $iend = strrpos($png, "\x00\x00\x00\x00IEND");
        if ($iend === false) {
            throw new \RuntimeException('PNG fixture has no IEND chunk.');
        }

        $data = "Comment\x00<script>inert metadata</script>";
        $chunkBody = 'tEXt' . $data;
        $chunk = pack('N', strlen($data))
            . $chunkBody
            . pack('N', crc32($chunkBody));

        return substr($png, 0, $iend) . $chunk . substr($png, $iend);
    }

    private static function mp4Bytes(): string
    {
        return pack('N', 20)
            . 'ftyp'
            . 'isom'
            . pack('N', 0)
            . 'isom'
            . pack('N', 8)
            . 'mdat';
    }

    private static function wavBytes(): string
    {
        return 'RIFF' . pack('V', 4) . 'WAVE';
    }
}

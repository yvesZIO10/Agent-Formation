<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioRequestException;
use Composio\Infrastructure\Http\ComposioClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class ComposioClientTest extends TestCase
{
    public function testItRefusesToCallAnythingWithoutAnApiKey(): void
    {
        $sent = null;
        $client = $this->client($this->transport(new Response(), $sent), apiKey: null);

        $this->assertFalse($client->isConfigured());

        try {
            $client->request('GET', '/api/v3.1/tools');
            $this->fail('An unconfigured client must not reach the network.');
        } catch (ComposioRequestException $exception) {
            $this->assertSame('Composio is not configured.', $exception->getMessage());
        }

        $this->assertNull($sent);
    }

    /**
     * The marker means « a key is stored », never « here is the key ». It
     * reached the option store once and Composio answered « Invalid API key:
     * __A**ED__ », which points nobody anywhere.
     */
    public function testThePreservationMarkerIsNotAKey(): void
    {
        $sent = null;
        $client = $this->client(
            $this->transport(new Response(), $sent),
            apiKey: OptionSecretPolicy::SENTINEL,
        );

        $this->assertFalse($client->isConfigured());

        try {
            $client->request('GET', '/api/v3.1/tools');
            $this->fail('The marker must not be sent as a key.');
        } catch (ComposioRequestException $exception) {
            $this->assertSame('Composio is not configured.', $exception->getMessage());
        }

        $this->assertNull($sent);
    }

    /** Le tableau de bord propose la cle sous forme de ligne d'environnement. */
    public function testAnEnvironmentLineIsReducedToItsKey(): void
    {
        $sent = null;
        $this->client(
            $this->transport($this->json(200, []), $sent),
            apiKey: 'COMPOSIO_API_KEY=ak_lavraiecle',
        )->request('GET', '/api/v3.1/tools');

        $this->assertInstanceOf(RequestInterface::class, $sent);
        $this->assertSame('ak_lavraiecle', $sent->getHeaderLine('x-api-key'));
    }

    public function testItAuthenticatesWithTheApiKeyHeader(): void
    {
        $sent = null;
        $this->client($this->transport($this->json(200, ['items' => []]), $sent))
            ->request('GET', '/api/v3.1/tools');

        $this->assertInstanceOf(RequestInterface::class, $sent);
        $this->assertSame('GET', $sent->getMethod());
        $this->assertSame(
            'https://backend.composio.dev/api/v3.1/tools',
            (string) $sent->getUri(),
        );
        $this->assertSame('secret-key', $sent->getHeaderLine('x-api-key'));
        $this->assertSame('application/json', $sent->getHeaderLine('Accept'));
        // No body was sent, so no content type should be announced.
        $this->assertSame('', $sent->getHeaderLine('Content-Type'));
    }

    public function testItSendsAJsonBodyWhenThereIsAPayload(): void
    {
        $sent = null;
        $this->client($this->transport($this->json(200, ['id' => 'ca_1']), $sent))->request(
            'POST',
            '/api/v3.1/connected_accounts/link',
            ['user_id' => '018f2c11-0000-7000-8000-000000000000'],
        );

        $this->assertInstanceOf(RequestInterface::class, $sent);
        $this->assertSame('application/json', $sent->getHeaderLine('Content-Type'));
        $this->assertSame(
            '{"user_id":"018f2c11-0000-7000-8000-000000000000"}',
            (string) $sent->getBody(),
        );
    }

    public function testAnErrorStatusCarriesTheCodeSoCallersCanBranch(): void
    {
        $client = $this->client(
            $this->transport($this->json(401, ['message' => 'Invalid API key']))
        );

        try {
            $client->request('GET', '/api/v3.1/tools');
            $this->fail('A 401 must not be returned as a successful payload.');
        } catch (ComposioRequestException $exception) {
            $this->assertSame(401, $exception->statusCode);
            $this->assertTrue($exception->needsReauthorization());
            $this->assertFalse($exception->isRateLimited());
            $this->assertStringContainsString('Invalid API key', $exception->getMessage());
        }
    }

    /**
     * The envelope below is what backend.composio.dev actually returned to a
     * request carrying a bad key. Reading only the top level, as this client
     * first did, threw the reason away and logged every failure identically.
     */
    public function testComposioNestsItsFailuresAndTheReasonIsKept(): void
    {
        $client = $this->client($this->transport($this->json(401, [
            'error' => [
                'message' => 'Invalid API key: ck_**d6HW',
                'code' => 801,
                'slug' => 'APIKey_InvalidAPIKey',
                'status' => 401,
            ],
        ])));

        try {
            $client->request('GET', '/api/v3.1/toolkits');
            $this->fail('A 401 must raise.');
        } catch (ComposioRequestException $exception) {
            $this->assertStringContainsString('Invalid API key', $exception->getMessage());
            $this->assertSame('APIKey_InvalidAPIKey', $exception->errorSlug);
        }
    }

    /**
     * A bad platform key and a lapsed personal authorization are both 401.
     * Confusing them would tell a whole workspace to reconnect their
     * mailboxes because an operator pasted the wrong key.
     */
    public function testABadPlatformKeyIsNotAPersonalReauthorization(): void
    {
        $client = $this->client($this->transport($this->json(401, [
            'error' => ['message' => 'Invalid API key', 'slug' => 'APIKey_InvalidAPIKey'],
        ])));

        try {
            $client->request('GET', '/api/v3.1/toolkits');
            $this->fail('A 401 must raise.');
        } catch (ComposioRequestException $exception) {
            $this->assertTrue($exception->isPlatformCredentialFailure());
            $this->assertFalse($exception->needsReauthorization());
        }
    }

    public function testALapsedConnectionStillAsksForReauthorization(): void
    {
        $client = $this->client($this->transport($this->json(401, [
            'error' => ['message' => 'Connected account is no longer valid', 'slug' => 'ConnectedAccount_Expired'],
        ])));

        try {
            $client->request('GET', '/api/v3.1/tools');
            $this->fail('A 401 must raise.');
        } catch (ComposioRequestException $exception) {
            $this->assertFalse($exception->isPlatformCredentialFailure());
            $this->assertTrue($exception->needsReauthorization());
        }
    }

    public function testARateLimitIsDistinguishedFromALostAuthorization(): void
    {
        $client = $this->client($this->transport($this->json(429, [])));

        try {
            $client->request('GET', '/api/v3.1/tools');
            $this->fail('A 429 must raise.');
        } catch (ComposioRequestException $exception) {
            $this->assertTrue($exception->isRateLimited());
            $this->assertFalse($exception->needsReauthorization());
        }
    }

    public function testAnEmptyBodyDecodesToAnEmptyArray(): void
    {
        $client = $this->client($this->transport(new Response('php://memory', 204)));

        $this->assertSame([], $client->request('DELETE', '/api/v3.1/x'));
    }

    public function testABareListIsWrappedSoTheReturnTypeHolds(): void
    {
        $client = $this->client($this->transport($this->json(200, ['a', 'b'])));

        $this->assertSame(
            ['items' => ['a', 'b']],
            $client->request('GET', '/api/v3.1/tools'),
        );
    }

    /**
     * The API key must never travel to a host an option row names. Outside
     * the test environment the configured base URL is ignored outright.
     */
    public function testTheConfiguredBaseUrlIsIgnoredOutsideTests(): void
    {
        $sent = null;
        $this->client(
            $this->transport($this->json(200, []), $sent),
            environment: 'prod',
            baseUrl: 'https://attacker.example',
        )->request('GET', '/api/v3.1/tools');

        $this->assertInstanceOf(RequestInterface::class, $sent);
        $this->assertStringStartsWith(
            'https://backend.composio.dev/',
            (string) $sent->getUri(),
        );
    }

    public function testATestBaseUrlIsAcceptedOnlyOnLoopback(): void
    {
        $sent = null;
        $this->client(
            $this->transport($this->json(200, []), $sent),
            environment: 'test',
            baseUrl: 'http://127.0.0.1:9001',
        )->request('GET', '/api/v3.1/tools');

        $this->assertInstanceOf(RequestInterface::class, $sent);
        $this->assertStringStartsWith('http://127.0.0.1:9001/', (string) $sent->getUri());

        $this->expectException(ComposioRequestException::class);
        $this->client(
            $this->transport($this->json(200, [])),
            environment: 'test',
            baseUrl: 'https://attacker.example',
        )->request('GET', '/api/v3.1/tools');
    }

    private function client(
        ClientInterface $transport,
        ?string $apiKey = 'secret-key',
        string $environment = 'prod',
        ?string $baseUrl = null,
    ): ComposioClient {
        return new ComposioClient(
            $transport,
            new RequestFactory(),
            new StreamFactory(),
            $apiKey,
            $environment,
            $baseUrl,
        );
    }

    /** @param array<mixed> $payload */
    private function json(int $status, array $payload): ResponseInterface
    {
        $response = new Response('php://memory', $status);
        $response->getBody()->write((string) json_encode($payload));
        $response->getBody()->rewind();

        return $response;
    }

    /** `$sent` receives the request that actually left, so it can be asserted on. */
    private function transport(
        ResponseInterface $response,
        ?RequestInterface &$sent = null,
    ): ClientInterface {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$sent, $response): ResponseInterface {
                $sent = $request;

                return $response;
            }
        );

        return $transport;
    }
}

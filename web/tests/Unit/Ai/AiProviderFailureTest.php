<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\Anthropic\Client as AnthropicClient;
use Ai\Infrastructure\Services\Cohere\Client as CohereClient;
use Ai\Infrastructure\Services\Speechify\Client as SpeechifyClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response\TextResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokKeyContext;

/**
 * US-107: what the application does when an AI provider refuses, is out of
 * quota, fails or does not answer. Providers are simulated: no request
 * leaves the test.
 */
final class AiProviderFailureTest extends TestCase
{
    private const PLATFORM_KEY = 'test-only-platform-key';
    private const WORKSPACE_KEY = 'test-only-workspace-key';

    /** @var list<RequestInterface> */
    private array $sent = [];

    /** @dataProvider providers */
    public function testSuccessfulCallGoesToTheProviderWithThePlatformKey(string $provider, string $host, string $header): void
    {
        $response = $this->client($provider, new JsonResponse(['ok' => true]))
            ->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->sent);
        self::assertSame('https', $this->sent[0]->getUri()->getScheme());
        self::assertSame($host, $this->sent[0]->getUri()->getHost());
        self::assertStringContainsString(self::PLATFORM_KEY, $this->sent[0]->getHeaderLine($header));
        self::assertSame('{"model":"test-model"}', (string) $this->sent[0]->getBody());
    }

    /** @dataProvider providers */
    public function testRefusedKeyIsReportedWithoutRevealingIt(string $provider): void
    {
        try {
            $this->client($provider, new JsonResponse(['error' => ['message' => 'invalid x-api-key']], 401))
                ->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);
            self::fail('A refused API key was not reported.');
        } catch (ApiException $exception) {
            self::assertStringContainsString('API key', $exception->getMessage());
            self::assertStringNotContainsString(self::PLATFORM_KEY, $exception->getMessage());
        }
    }

    /** @dataProvider providers */
    public function testExhaustedQuotaStopsTheCallAndIsNotRetriedBlindly(string $provider): void
    {
        try {
            $this->client($provider, new JsonResponse(
                ['error' => ['type' => 'rate_limit_error', 'message' => 'quota exceeded'], 'message' => 'quota exceeded'],
                429,
                ['Retry-After' => '3600'],
            ))->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);
            self::fail('An exhausted quota was not reported.');
        } catch (ApiException $exception) {
            self::assertStringContainsString('quota exceeded', $exception->getMessage());
            self::assertStringNotContainsString(self::PLATFORM_KEY, $exception->getMessage());
        }

        // One request only: no silent loop on a provider that says stop.
        self::assertCount(1, $this->sent);
    }

    /**
     * @dataProvider providerErrors
     */
    public function testProviderFailureIsReportedAsAnApiError(string $provider, ResponseInterface $response): void
    {
        $this->expectException(ApiException::class);

        $this->client($provider, $response)->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);
    }

    /** @return iterable<string, array{string, ResponseInterface}> */
    public static function providerErrors(): iterable
    {
        foreach (array_keys(iterator_to_array(self::providers())) as $provider) {
            yield $provider . ', internal error' => [$provider, new JsonResponse(['error' => ['type' => 'api_error']], 500)];
            yield $provider . ', overloaded' => [$provider, new JsonResponse(['error' => ['type' => 'overloaded_error']], 529)];
            yield $provider . ', gateway page' => [$provider, new TextResponse('<html>Bad Gateway</html>', 502)];
            yield $provider . ', bad request' => [$provider, new JsonResponse(['message' => 'model not found'], 404)];
        }
    }

    /** @dataProvider providers */
    public function testProviderThatDoesNotAnswerFailsTheCallInsteadOfHanging(string $provider): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willThrowException(
            new class ('Idle timeout reached') extends RuntimeException implements NetworkExceptionInterface {
                public function getRequest(): RequestInterface
                {
                    return (new RequestFactory())->createRequest('POST', 'https://provider.example.test');
                }
            },
        );

        $this->expectException(NetworkExceptionInterface::class);

        $this->build($provider, $http)->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function providers(): iterable
    {
        yield 'anthropic' => ['anthropic', 'api.anthropic.com', 'X-Api-Key'];
        yield 'cohere' => ['cohere', 'api.cohere.com', 'Authorization'];
        yield 'speechify' => ['speechify', 'api.sws.speechify.com', 'Authorization'];
    }

    public function testWorkspaceKeyIsUsedBeforeThePlatformKey(): void
    {
        $context = new ByokKeyContext();
        $context->set(ByokProvider::Anthropic, self::WORKSPACE_KEY);
        $client = $this->anthropic($this->http(new JsonResponse(['ok' => true])), $context);

        $client->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);

        self::assertTrue($client->hasCustomKey());
        self::assertSame(self::WORKSPACE_KEY, $this->sent[0]->getHeaderLine('X-Api-Key'));
    }

    public function testPlatformKeyIsTheFallbackWhenTheWorkspaceBroughtNone(): void
    {
        $context = new ByokKeyContext();
        $context->set(ByokProvider::Anthropic, '');
        $client = $this->anthropic($this->http(new JsonResponse(['ok' => true])), $context);

        $client->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);

        self::assertFalse($client->hasCustomKey());
        self::assertSame(self::PLATFORM_KEY, $this->sent[0]->getHeaderLine('X-Api-Key'));
    }

    public function testKeyOfAnotherProviderIsNeverSentToThisOne(): void
    {
        $context = new ByokKeyContext();
        $context->set(ByokProvider::OpenAI, self::WORKSPACE_KEY);
        $client = $this->anthropic($this->http(new JsonResponse(['ok' => true])), $context);

        $client->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);

        self::assertSame(self::PLATFORM_KEY, $this->sent[0]->getHeaderLine('X-Api-Key'));
    }

    public function testRefusedWorkspaceKeyDoesNotSilentlyFallBackToThePlatformKey(): void
    {
        // Falling back would bill the platform for a workspace that chose to
        // pay its own usage.
        $context = new ByokKeyContext();
        $context->set(ByokProvider::Anthropic, self::WORKSPACE_KEY);
        $client = $this->anthropic($this->http(new JsonResponse(['error' => ['message' => 'invalid key']], 401)), $context);

        try {
            $client->sendRequest('POST', '/v1/messages', ['model' => 'test-model']);
            self::fail('A refused workspace key was not reported.');
        } catch (ApiException) {
            self::assertCount(1, $this->sent);
            self::assertSame(self::WORKSPACE_KEY, $this->sent[0]->getHeaderLine('X-Api-Key'));
        }
    }

    public function testProviderWithoutConfiguredKeyIsNotCalled(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('sendRequest');

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Speechify API key is not set.');

        (new SpeechifyClient($http, new RequestFactory(), new StreamFactory(), null))
            ->sendRequest('POST', '/v1/audio/speech', ['input' => 'text']);
    }

    private function client(string $provider, ResponseInterface $response): AnthropicClient|CohereClient|SpeechifyClient
    {
        return $this->build($provider, $this->http($response));
    }

    private function build(string $provider, ClientInterface $http): AnthropicClient|CohereClient|SpeechifyClient
    {
        return match ($provider) {
            'anthropic' => $this->anthropic($http, null),
            'cohere' => new CohereClient($http, new RequestFactory(), new StreamFactory(), self::PLATFORM_KEY),
            'speechify' => new SpeechifyClient($http, new RequestFactory(), new StreamFactory(), self::PLATFORM_KEY),
        };
    }

    private function anthropic(ClientInterface $http, ?ByokKeyContext $context): AnthropicClient
    {
        return new AnthropicClient($http, new RequestFactory(), new StreamFactory(), self::PLATFORM_KEY, $context);
    }

    private function http(ResponseInterface $response): ClientInterface
    {
        $http = $this->createMock(ClientInterface::class);
        $http->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use ($response) {
            $this->sent[] = $request;

            return $response;
        });

        return $http;
    }
}

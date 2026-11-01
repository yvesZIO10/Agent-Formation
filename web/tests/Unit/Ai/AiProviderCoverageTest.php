<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\Aimlapi\Client as AimlapiClient;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ElevenLabs\Client as ElevenLabsClient;
use Ai\Infrastructure\Services\ElevenLabs\SpeechService;
use Ai\Infrastructure\Services\Luma\Client as LumaClient;
use Ai\Infrastructure\Services\Ollama\Client as OllamaClient;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Ai\Infrastructure\Services\StabilityAi\Client as StabilityAiClient;
use Ai\Infrastructure\Services\xAi\Client as XAiClient;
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
use Shared\Infrastructure\Providers\HttpClientServiceProvider;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * C2-23: the six AI clients that US-107 left untested, when the provider
 * refuses the key, is out of quota, fails or does not answer. Providers are
 * simulated: no request leaves the test.
 */
final class AiProviderCoverageTest extends TestCase
{
    private const PLATFORM_KEY = 'test-only-platform-key';

    /** @var list<RequestInterface> */
    private array $sent = [];

    /** @dataProvider providers */
    public function testRefusedKeyIsReportedWithoutRevealingIt(string $provider): void
    {
        try {
            $this->send($provider, new JsonResponse(['detail' => ['message' => 'invalid api key']], 401));
            self::fail('A refused API key was not reported.');
        } catch (ApiException $exception) {
            self::assertStringNotContainsString(self::PLATFORM_KEY, $exception->getMessage());
            if ($provider !== 'ollama') {
                self::assertStringContainsString('API key', $exception->getMessage());
            }
        }

        self::assertCount(1, $this->sent, 'a refused key is not retried');
    }

    /** @dataProvider providers */
    public function testExhaustedQuotaStopsTheCallAndIsNotRetriedBlindly(string $provider): void
    {
        try {
            $this->send($provider, new JsonResponse(
                [
                    'detail' => ['message' => 'quota exceeded'],
                    'error' => ['message' => 'quota exceeded'],
                    'message' => 'quota exceeded',
                ],
                429,
                ['Retry-After' => '3600'],
            ));
            self::fail('An exhausted quota was not reported.');
        } catch (ApiException $exception) {
            self::assertStringNotContainsString(self::PLATFORM_KEY, $exception->getMessage());
        }

        self::assertCount(1, $this->sent);
    }

    /**
     * @dataProvider providerErrors
     */
    public function testProviderFailureIsReportedAsAnApiError(string $provider, ResponseInterface $response): void
    {
        $this->expectException(ApiException::class);

        $this->send($provider, $response);
    }

    /** @return iterable<string, array{string, ResponseInterface}> */
    public static function providerErrors(): iterable
    {
        foreach (self::providers() as $name => [$provider]) {
            yield $name . ', 500 json' => [$provider, new JsonResponse(['error' => ['message' => 'internal']], 500)];
            yield $name . ', 503 json' => [$provider, new JsonResponse(['detail' => 'overloaded'], 503)];
            yield $name . ', 502 html' => [$provider, new TextResponse('<html>Bad Gateway</html>', 502)];
            yield $name . ', 404' => [$provider, new JsonResponse(['message' => 'not found'], 404)];
        }
    }

    /** @dataProvider providers */
    public function testSilentProviderIsAbandonedAfterTheTimeout(string $provider): void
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

        $this->request($this->build($provider, $http));
    }

    /** @dataProvider providers */
    public function testSuccessfulCallIsHandedBack(string $provider): void
    {
        $response = $this->send($provider, new JsonResponse(['ok' => true]));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->sent);
    }

    /** @return iterable<string, array{string}> */
    public static function providers(): iterable
    {
        yield 'elevenlabs' => ['elevenlabs'];
        yield 'ollama' => ['ollama'];
        yield 'stabilityai' => ['stabilityai'];
        yield 'aimlapi' => ['aimlapi'];
        yield 'luma' => ['luma'];
        yield 'xai' => ['xai'];
    }

    public function testAnElevenLabsErrorIsNeverTakenForAVoiceList(): void
    {
        $service = new SpeechService(
            $this->http(new JsonResponse(['detail' => ['message' => 'invalid api key']], 401)),
            new RequestFactory(),
            $this->createStub(CostCalculator::class),
            self::PLATFORM_KEY,
        );

        $this->expectException(ApiException::class);

        iterator_to_array($service->getVoiceList());
    }

    public function testOutboundCallsNoLongerWaitTenMinutesForASilentProvider(): void
    {
        $options = (new HttpClientServiceProvider())->clientOptions();

        self::assertSame(120, $options['timeout']);
        self::assertSame(600, $options['max_duration']);
        self::assertSame(0, $options['max_redirects']);
    }

    public function testTheOutboundTimeoutsCanBeTunedByTheEnvironment(): void
    {
        $previous = [$_ENV['OUTBOUND_HTTP_IDLE_TIMEOUT'] ?? null, $_ENV['OUTBOUND_HTTP_MAX_DURATION'] ?? null];
        $_ENV['OUTBOUND_HTTP_IDLE_TIMEOUT'] = '30';
        $_ENV['OUTBOUND_HTTP_MAX_DURATION'] = 'not a number';

        try {
            $options = (new HttpClientServiceProvider())->clientOptions();
        } finally {
            [$_ENV['OUTBOUND_HTTP_IDLE_TIMEOUT'], $_ENV['OUTBOUND_HTTP_MAX_DURATION']] = $previous;
            foreach (['OUTBOUND_HTTP_IDLE_TIMEOUT', 'OUTBOUND_HTTP_MAX_DURATION'] as $name) {
                if ($_ENV[$name] === null) {
                    unset($_ENV[$name]);
                }
            }
        }

        self::assertSame(30, $options['timeout']);
        self::assertSame(600, $options['max_duration'], 'an invalid value falls back to the default');
    }

    private function send(string $provider, ResponseInterface $response): ResponseInterface
    {
        return $this->request($this->build($provider, $this->http($response)));
    }

    private function request(object $client): ResponseInterface
    {
        $body = ['model' => 'test-model'];

        return match (true) {
            $client instanceof ElevenLabsClient => $client->sendRequest('POST', '/text-to-speech/voice', $body),
            $client instanceof OllamaClient => $client->sendRequest('POST', '/api/generate', $body),
            $client instanceof StabilityAiClient => $client->sendRequest('POST', '/v2beta/stable-image/generate/core'),
            $client instanceof AimlapiClient => $client->sendRequest('POST', '/v2/generate/audio/suno-ai/clip/', $body),
            $client instanceof LumaClient => $client->sendRequest('POST', 'dream-machine/v1/generations', $body),
            $client instanceof XAiClient => $client->sendRequest('POST', '/v1/chat/completions', $body),
        };
    }

    private function build(string $provider, ClientInterface $http): object
    {
        $factory = new RequestFactory();
        $streams = new StreamFactory();
        $policy = new AuthenticatedProviderRequestPolicy();

        return match ($provider) {
            'elevenlabs' => new ElevenLabsClient($http, $factory, $streams, self::PLATFORM_KEY),
            'ollama' => new OllamaClient($http, $factory, $streams, $this->registry()),
            'stabilityai' => new StabilityAiClient($http, $factory, $streams, $policy, '1.0.0', self::PLATFORM_KEY),
            'aimlapi' => new AimlapiClient($http, $factory, $streams, $policy, self::PLATFORM_KEY),
            'luma' => new LumaClient($http, $factory, $streams, self::PLATFORM_KEY),
            'xai' => new XAiClient($http, $factory, $streams, $policy, self::PLATFORM_KEY),
        };
    }

    private function registry(): ModelRegistry
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(static fn (mixed $offset): mixed => match ($offset) {
            'directory' => ['ollama' => ['server' => 'http://ollama.example.test:11434']],
            default => null,
        });
        $registry->method('offsetExists')->willReturn(true);

        return $registry;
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

<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

final class OpenAiClientRetryTest extends TestCase
{
    public function testRateLimitRetriesAtMostThreeTimes(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::exactly(4))
            ->method('sendRequest')
            ->willReturn($this->rateLimitedResponse());
        $client = $this->client($http);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('rate-limiting requests');

        $client->sendRequest('POST', '/v1/responses', ['model' => 'test']);
    }

    public function testThirdRetryCanCompleteSuccessfully(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::exactly(4))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                $this->rateLimitedResponse(),
                $this->rateLimitedResponse(),
                $this->rateLimitedResponse(),
                (new Response())->withStatus(200)
            );

        $response = $this->client($http)->sendRequest(
            'POST',
            '/v1/responses',
            ['model' => 'test']
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRetryAfterAboveThirtySecondsIsRejectedWithoutSleeping(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())
            ->method('sendRequest')
            ->willReturn(
                (new Response())
                    ->withStatus(429)
                    ->withHeader('Retry-After', '31')
            );

        $this->expectException(ApiException::class);
        $this->client($http)->sendRequest('GET', '/v1/models');
    }

    public function testMultipartFileDescriptorKeepsFilenameAndContentType(): void
    {
        $multipartBody = '';
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(
                static function ($request) use (&$multipartBody): bool {
                    $multipartBody = (string) $request->getBody();

                    return true;
                }
            ))
            ->willReturn((new Response())->withStatus(200));

        $this->client($http)->sendRequest(
            'POST',
            '/v1/audio/transcriptions',
            [
                'file' => [
                    'resource' => (new StreamFactory())->createStream('audio-bytes'),
                    'filename' => 'recording.webm',
                    'headers' => ['Content-Type' => 'audio/webm'],
                ],
                'model' => 'whisper-1',
            ],
            headers: ['Content-Type' => 'multipart/form-data'],
        );

        self::assertStringContainsString(
            'name="file"; filename="recording.webm"',
            $multipartBody,
        );
        self::assertStringContainsString('Content-Type: audio/webm', $multipartBody);
        self::assertStringContainsString('audio-bytes', $multipartBody);
    }

    /** C2-23: two minutes of silence end a call, except one that answers in one block. */
    public function testOnlyABlockAnswerWaitsLongerThanTheIdleLimit(): void
    {
        $seen = [];
        $mock = new \Symfony\Component\HttpClient\MockHttpClient(
            static function (string $method, string $url, array $options) use (&$seen) {
                $seen[] = [(int) $options['timeout'], (int) $options['max_duration']];

                return new \Symfony\Component\HttpClient\Response\MockResponse('{}', ['http_code' => 200]);
            }
        );
        $http = (new \Symfony\Component\HttpClient\Psr18Client($mock))
            ->withOptions((new \Shared\Infrastructure\Providers\HttpClientServiceProvider())->clientOptions());

        $this->client($http)->sendRequest('POST', '/v1/responses', ['model' => 'test']);
        $this->client($http)->sendRequest('POST', '/v1/images/generations', ['model' => 'test'], timeout: Client::BLOCK_ANSWER_TIMEOUT);

        self::assertSame([[120, 600], [300, 600]], $seen);
    }

    /** 27/10 : les morceaux d'une longue réunion partent ensemble ; un refusé repart seul. */
    public function testPartsAreSentAtOnceAndAFailedOneAlone(): void
    {
        $sent = [];
        $parallel = new \Symfony\Component\HttpClient\MockHttpClient(
            function (string $method, string $url, array $options) use (&$sent) {
                $sent[] = $options['body'];

                return count($sent) === 2
                    ? new \Symfony\Component\HttpClient\Response\MockResponse('{}', ['http_code' => 500])
                    : new \Symfony\Component\HttpClient\Response\MockResponse('{"text":"part ' . count($sent) . '"}');
            }
        );
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')
            ->willReturn((new Response('php://memory', 200))->withBody((new StreamFactory())->createStream('{"text":"again"}')));
        $client = new Client($http, new RequestFactory(), new StreamFactory(), new AuthenticatedProviderRequestPolicy(),
            apiKey: 'test-key', http: $parallel);

        $answers = $client->sendConcurrently('/v1/audio/transcriptions', [
            ['file' => ['resource' => 'one', 'filename' => 'a.webm'], 'model' => 'm'],
            ['file' => ['resource' => 'two', 'filename' => 'b.webm'], 'model' => 'm'],
            ['file' => ['resource' => 'three', 'filename' => 'c.webm'], 'model' => 'm'],
        ], 900);

        self::assertSame(['{"text":"part 1"}', '{"text":"again"}', '{"text":"part 3"}'], $answers);
        self::assertStringContainsString('filename="b.webm"', (string) $sent[1]);
    }

    private function client(ClientInterface $http): Client
    {
        return new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            new AuthenticatedProviderRequestPolicy(),
            apiKey: 'test-key'
        );
    }

    private function rateLimitedResponse(): Response
    {
        return (new Response())
            ->withStatus(429)
            ->withHeader('Retry-After', '0');
    }
}

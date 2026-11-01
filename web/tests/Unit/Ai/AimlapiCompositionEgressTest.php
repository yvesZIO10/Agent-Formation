<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Aimlapi\Client;
use Ai\Infrastructure\Services\Aimlapi\CompositionService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AimlapiCompositionEgressTest extends TestCase
{
    public function testCompositionMediaNeverUsesAuthenticatedApiClient(): void
    {
        $api = $this->createMock(Client::class);
        $api
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                $this->jsonResponse(['clip_ids' => ['clip-1']], 201),
                $this->jsonResponse([
                    'id' => 'clip-1',
                    'status' => 'completed',
                    'audio_url' => 'https://cdn.aimlapi.com/output.wav',
                    'image_url' => null,
                    'metadata' => ['prompt' => 'prompt', 'tags' => 'ambient'],
                    'title' => 'Track',
                ]),
            );
        $seenOptions = null;
        $http = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$seenOptions): MockResponse {
            $seenOptions = $options;
            return new MockResponse(self::wavBytes(), [
                'response_headers' => ['content-type: audio/wav'],
            ]);
        });
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
        $mediaFetcher = new ProviderMediaFetcher(
            new PublicHttpFetcher(
                $http,
                new WebResearchUrlGuard($resolver),
            ),
            true,
        );
        $calculator = $this->createMock(CostCalculator::class);
        $calculator
            ->expects(self::once())
            ->method('calculate')
            ->with(157500, self::isInstanceOf(Model::class))
            ->willReturn(new CreditCount(1));
        $service = new CompositionService(
            $api,
            $mediaFetcher,
            new StreamFactory(),
            $calculator,
        );

        $responses = iterator_to_array($service->generateComposition(
            new Model('aimlapi/chirp-v3.5'),
            ['prompt' => 'prompt'],
        ));

        self::assertCount(1, $responses);
        self::assertSame(self::wavBytes(), (string) $responses[0]->audioContent);
        self::assertSame('wav', $responses[0]->extension);
        self::assertSame('audio/wav', $responses[0]->contentType);
        self::assertSame(
            '93.184.216.34',
            $seenOptions['resolve']['cdn.aimlapi.com'] ?? null,
        );
        foreach (array_keys($seenOptions['headers'] ?? []) as $header) {
            self::assertNotSame('authorization', strtolower((string) $header));
        }
    }

    private function jsonResponse(array $payload, int $status = 200): Response
    {
        $response = (new Response())
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode(
            $payload,
            JSON_THROW_ON_ERROR,
        ));
        $response->getBody()->rewind();

        return $response;
    }

    private static function wavBytes(): string
    {
        return 'RIFF' . pack('V', 4) . 'WAVE';
    }
}

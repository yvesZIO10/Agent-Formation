<?php

declare(strict_types=1);

namespace Tests\Agent;

use Agent\Infrastructure\SceneVideoGenerator;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

final class SceneVideoGeneratorTest extends TestCase
{
    public function testResolvesModelForNonWidescreenAspectRatios(): void
    {
        self::assertSame('google/veo-3.1', SceneVideoGenerator::resolveModelForAspect('google/veo-3.1', '16:9'));
        self::assertSame('google/veo-3.1', SceneVideoGenerator::resolveModelForAspect('google/veo-3.1', '9:16'));
        self::assertSame('bytedance/seedance-2.5', SceneVideoGenerator::resolveModelForAspect('google/veo-3.1', '1:1'));
        self::assertSame('bytedance/seedance-2.5', SceneVideoGenerator::resolveModelForAspect('google/veo-3.1', '4:3'));
        self::assertSame('black-forest-labs/flux-3-video', SceneVideoGenerator::resolveModelForAspect('black-forest-labs/flux-3-video', '1:1'));
    }

    public function testNormalizesDurationsPerModelFamily(): void
    {
        self::assertSame(4, SceneVideoGenerator::normalizeDuration('google/veo-3.1', 3));
        self::assertSame(4, SceneVideoGenerator::normalizeDuration('google/veo-3.1', 4));
        self::assertSame(6, SceneVideoGenerator::normalizeDuration('google/veo-3.1', 5));
        self::assertSame(6, SceneVideoGenerator::normalizeDuration('google/veo-3.1', 6));
        self::assertSame(8, SceneVideoGenerator::normalizeDuration('google/veo-3.1', 7));
        self::assertSame(8, SceneVideoGenerator::normalizeDuration('google/veo-3.1', 10));
        self::assertSame(5, SceneVideoGenerator::normalizeDuration('black-forest-labs/flux-3-video', 4));
        self::assertSame(9, SceneVideoGenerator::normalizeDuration('bytedance/seedance-2.5', 9));
    }

    public function testSubmitsPollsAndDownloadsMp4Clip(): void
    {
        $fakeMp4 = "\x00\x00\x00\x18ftypisom" . str_repeat("\x00", 6000);
        $calls = [];
        $http = new class ($fakeMp4, $calls) implements GuardedClientInterface {
            /** @param list<array{method:string,uri:string,body:string}> $calls */
            public function __construct(private string $mp4, public array &$calls)
            {
            }

            public function withHttpsOnly(): static { return $this; }
            public function withMaxBytes(int $bytes): static { return $this; }
            public function withMaxDuration(float $seconds): static { return $this; }
            public function withIdleTimeout(float $seconds): static { return $this; }
            public function sendStreaming(RequestInterface $request): StreamedResponse
            {
                throw new \RuntimeException('not used');
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $uri = (string) $request->getUri();
                $this->calls[] = [
                    'method' => $request->getMethod(),
                    'uri' => $uri,
                    'body' => (string) $request->getBody(),
                ];
                if ($request->getMethod() === 'POST' && str_ends_with($uri, '/v1/videos')) {
                    return self::reply(202, ['Content-Type' => 'application/json'], (string) json_encode([
                        'id' => 'vid-job-123',
                        'polling_url' => '/api/v1/videos/vid-job-123',
                        'status' => 'processing',
                    ], JSON_THROW_ON_ERROR));
                }
                if ($request->getMethod() === 'GET' && str_ends_with($uri, '/v1/videos/vid-job-123')) {
                    return self::reply(200, ['Content-Type' => 'application/json'], (string) json_encode([
                        'id' => 'vid-job-123',
                        'status' => 'completed',
                        'unsigned_urls' => ['/api/v1/videos/vid-job-123/content'],
                        'usage' => ['cost' => 1.2],
                    ], JSON_THROW_ON_ERROR));
                }
                if ($request->getMethod() === 'GET' && str_ends_with($uri, '/v1/videos/vid-job-123/content')) {
                    return self::reply(200, ['Content-Type' => 'video/mp4'], $this->mp4);
                }

                return self::reply(404, [], 'not found');
            }

            /** @param array<string,string> $headers */
            private static function reply(int $status, array $headers, string $body): ResponseInterface
            {
                return new Response((new StreamFactory())->createStream($body), $status, $headers);
            }
        };

        $gen = new SceneVideoGenerator($http, new RequestFactory(), new StreamFactory(), 'sk-or-test-key', null);
        self::assertTrue($gen->isConfigured());
        self::assertSame('bytedance/seedance-2.5', $gen->configuredModel());

        $res = $gen->generate('Slow cinematic dolly through a modern sunlit office', 6, '16:9', '1080p');
        self::assertSame('video/mp4', $res['mime']);
        self::assertSame('mp4', $res['ext']);
        self::assertSame('bytedance/seedance-2.5', $res['model']);
        self::assertSame(6, $res['duration']);
        self::assertSame(1.2, $res['cost_usd']);
        self::assertSame($fakeMp4, $res['bytes']);
        self::assertCount(3, $calls);

        $submitted = json_decode($calls[0]['body'], true);
        self::assertSame('bytedance/seedance-2.5', $submitted['model']);
        self::assertFalse($submitted['generate_audio']);
        self::assertSame('1080p', $submitted['resolution']);
    }
}

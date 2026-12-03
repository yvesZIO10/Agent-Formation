<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Infrastructure\SceneVisualGenerator;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

final class SceneVisualGeneratorTest extends TestCase
{
    /** The film studio sends its prompt as written, with the character sheets the drawing must match. */
    public function testReferencesAndARawPromptReachTheProvider(): void
    {
        $png = "\x89PNG\r\n\x1a\n" . str_repeat('x', 400);
        $http = new class ($png) implements GuardedClientInterface {
            /** @var list<array{uri:string,body:array<string,mixed>}> */
            public array $calls = [];

            public function __construct(private string $png)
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
                if (str_ends_with((string) $request->getUri(), '/v1/images/models')) {
                    $models = ['data' => [['id' => SceneVisualGenerator::OPENROUTER_DEFAULT_MODEL, 'supported_parameters' => ['aspect_ratio' => ['values' => ['1:1', '4:3', '16:9', '21:9', 'auto']]]]]];

                    return new Response((new StreamFactory())->createStream((string) json_encode($models)), 200);
                }
                $this->calls[] = ['uri' => (string) $request->getUri(), 'body' => json_decode((string) $request->getBody(), true)];

                $body = (new StreamFactory())->createStream((string) json_encode(['data' => [['b64_json' => base64_encode($this->png)]]]));

                return new Response($body, 200);
            }
        };
        $openRouter = new SceneVisualGenerator($http, new RequestFactory(), new StreamFactory(), 'cle-openrouter');
        $made = $openRouter->generate('A manga panel.', '2.35:1', null, [['bytes' => 'feuille', 'mime' => 'image/png']], raw: true);
        self::assertSame($png, $made['bytes']);
        self::assertSame('https://openrouter.ai/api/v1/images', $http->calls[0]['uri']);
        self::assertSame('A manga panel.', $http->calls[0]['body']['prompt'], 'no suffix on a raw prompt');
        self::assertSame('21:9', $http->calls[0]['body']['aspect_ratio'], 'a cinema format goes to the nearest the model draws');
        self::assertSame(
            [['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . base64_encode('feuille')]]],
            $http->calls[0]['body']['input_references'],
        );

        $openRouter->generate('A studio photo.');
        self::assertStringContainsString('NO text', $http->calls[1]['body']['prompt'], 'the chat keeps its suffix');
        self::assertArrayNotHasKey('input_references', $http->calls[1]['body']);

        $openAi = new SceneVisualGenerator($http, new RequestFactory(), new StreamFactory(), null, 'cle-openai');
        $openAi->generate('A manga panel.', '2.35:1', null, [['bytes' => 'feuille', 'mime' => 'image/png']], raw: true);
        self::assertSame('https://api.openai.com/v1/images/edits', $http->calls[2]['uri'], 'references go through the edits endpoint');
        self::assertSame([['image_url' => 'data:image/png;base64,' . base64_encode('feuille')]], $http->calls[2]['body']['images']);
        self::assertSame('1888x800', $http->calls[2]['body']['size'], 'the exact size of a cinema format, in multiples of 16');
        $openAi->generate('A studio photo.');
        self::assertSame('https://api.openai.com/v1/images/generations', $http->calls[3]['uri']);
        self::assertSame('1536x1024', $http->calls[3]['body']['size'], 'the chat keeps its sizes');
    }

    public function testTheNearestFormatAModelDraws(): void
    {
        $gemini = ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'];
        self::assertSame('21:9', SceneVisualGenerator::nearestAspect('2.35:1', $gemini));
        self::assertSame('3:2', SceneVisualGenerator::nearestAspect('3:2', $gemini));
        self::assertSame('4:5', SceneVisualGenerator::nearestAspect('4:5', $gemini));
        self::assertSame('16:9', SceneVisualGenerator::nearestAspect('2:1', $gemini));
        self::assertSame('16:9', SceneVisualGenerator::nearestAspect('2.35:1', ['16:9', '1:1']));
        self::assertSame('16:9', SceneVisualGenerator::nearestAspect('nonsense', $gemini));
        self::assertSame('1520x1008', SceneVisualGenerator::exactSize(1.5));
        self::assertSame('2112x704', SceneVisualGenerator::exactSize(9.0), 'never wider than 3:1');
    }
}

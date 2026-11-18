<?php

declare(strict_types=1);

namespace Tests\Support;

use Assistant\Application\Words;
use Assistant\Infrastructure\Embeddings;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

/**
 * OpenAI embeddings, played: each text a vector of its words, so that texts sharing words are close. Keeps every
 * text it was asked for, to count what an indexing pass paid.
 */
final class FakeEmbeddingsClient implements GuardedClientInterface
{
    /** @var list<string> */
    public array $texts = [];

    public function withHttpsOnly(): static
    {
        return $this;
    }

    public function withMaxBytes(int $bytes): static
    {
        return $this;
    }

    public function withMaxDuration(float $seconds): static
    {
        return $this;
    }

    public function withIdleTimeout(float $seconds): static
    {
        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (!str_ends_with($request->getUri()->getPath(), '/v1/embeddings')) {
            throw new RuntimeException('Not an embeddings request.');
        }
        $input = json_decode((string) $request->getBody(), true)['input'];
        $data = [];
        foreach ($input as $index => $text) {
            $this->texts[] = $text;
            $vector = array_fill(0, Embeddings::DIMENSIONS, 0.0);
            foreach (Words::of($text) as $word) {
                $vector[crc32($word) % Embeddings::DIMENSIONS] += 1.0;
            }
            $vector[0] += 0.001;
            $data[] = ['index' => $index, 'embedding' => $vector];
        }

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['data' => $data]));
    }

    public function sendStreaming(RequestInterface $request): StreamedResponse
    {
        throw new RuntimeException('Not used.');
    }
}

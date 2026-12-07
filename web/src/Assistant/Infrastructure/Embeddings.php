<?php

declare(strict_types=1);

namespace Assistant\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * The meaning of a text as numbers (lot 7, the founder's choice): OpenAI text-embedding-3-small, with the key of the
 * voice-over. The model is fixed with the index: another one gives vectors of another size, so changing it means
 * computing every fragment again.
 */
final class Embeddings
{
    public const MODEL = 'text-embedding-3-small';
    public const DIMENSIONS = 1536;
    private const BATCH = 64;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.openai.api_key')]
        private ?string $apiKey = null,
        private string $baseUrl = 'https://api.openai.com',
        private ?CreditMeter $meter = null,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    /**
     * @param list<string> $texts
     * @return list<list<float>> one vector per text, in the same order
     */
    public function embed(array $texts): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('No OpenAI key: the meaning of the texts cannot be computed.');
        }
        $vectors = [];
        foreach (array_chunk($texts, self::BATCH) as $batch) {
            $request = $this->requests->createRequest('POST', rtrim($this->baseUrl, '/') . '/v1/embeddings')
                ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey))
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream((string) json_encode(['model' => self::MODEL, 'input' => $batch])));
            $response = $this->http->withHttpsOnly()->withMaxDuration(60)->sendRequest($request);
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException("OpenAI answered {$response->getStatusCode()} to the embeddings.");
            }
            try {
                $answer = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
                $data = $answer['data'] ?? null;
                // Crédit unifié: the tokens OpenAI read.
                $this->meter?->charge('files', ['openai/' . self::MODEL . ':input' => $answer['usage']['prompt_tokens'] ?? null], self::MODEL);
            } catch (JsonException $unreadable) {
                throw new RuntimeException('OpenAI answered the embeddings with no JSON.', previous: $unreadable);
            }
            if (!is_array($data) || count($data) !== count($batch)) {
                throw new RuntimeException('OpenAI did not answer one vector per text.');
            }
            usort($data, static fn(array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
            foreach ($data as $one) {
                $vector = $one['embedding'] ?? null;
                if (!is_array($vector) || count($vector) !== self::DIMENSIONS) {
                    throw new RuntimeException('OpenAI answered a vector of another size.');
                }
                $vectors[] = array_map('floatval', array_values($vector));
            }
        }

        return $vectors;
    }

    /** @param list<float> $vector */
    public static function pack(array $vector): string
    {
        return pack('g*', ...$vector);
    }

    /** @return list<float> */
    public static function unpack(string $bytes): array
    {
        return array_values(unpack('g*', $bytes) ?: []);
    }
}

<?php

declare(strict_types=1);

namespace Assistant\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Doctrine\DBAL\Connection;
use Easy\Container\Attributes\Inject;
use JsonException;
use Learning\Application\Certificates;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * The meaning of a text as numbers, by the model the back office chose. All give vectors of the same size, so the index
 * stays as it is; but those of two models cannot be compared: each fragment keeps the name of the model that read it,
 * and the cron reads again those of another one (KnowledgeIndex, WorkspaceKnowledge).
 */
final class Embeddings
{
    public const MODEL = 'text-embedding-3-small';
    /**
     * `alike`: from this closeness on, two questions say the same thing (measured on 18/11 and 28/12/2026).
     *
     * @var array<string,array{label:string,provider:string,alike:float}>
     */
    public const MODELS = [
        self::MODEL => ['label' => 'OpenAI text-embedding-3-small', 'provider' => 'openai', 'alike' => 0.75],
        'text-embedding-3-large' => ['label' => 'OpenAI text-embedding-3-large', 'provider' => 'openai', 'alike' => 0.75],
        'gemini-embedding-2' => ['label' => 'Gemini Embedding 2', 'provider' => 'google', 'alike' => 0.9],
    ];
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
        #[Inject('option.google.api_key')]
        private ?string $googleKey = null,
        private ?Connection $db = null,
    ) {
    }

    /** Read each time: an option injected stays as it was in a long process. */
    public function model(): string
    {
        $set = $this->db === null ? null : Certificates::platform($this->db, 'assistant')['embedding_model'] ?? null;

        return is_string($set) && isset(self::MODELS[$set]) ? $set : self::MODEL;
    }

    public function isConfigured(?string $model = null): bool
    {
        return trim((string) (self::MODELS[$model ?? $this->model()]['provider'] === 'google' ? $this->googleKey : $this->apiKey)) !== '';
    }

    /**
     * @param list<string> $texts
     * @param bool $question what is searched, not what is kept: Gemini reads them apart
     * @return list<list<float>> one vector per text, in the same order
     */
    public function embed(array $texts, bool $question = false, ?string $model = null): array
    {
        $model ??= $this->model();
        if (!$this->isConfigured($model)) {
            throw new RuntimeException('No key: the meaning of the texts cannot be computed.');
        }
        $google = self::MODELS[$model]['provider'] === 'google';
        $vectors = [];
        foreach (array_chunk($texts, self::BATCH) as $batch) {
            $request = $google
                ? $this->requests->createRequest('POST', "https://generativelanguage.googleapis.com/v1beta/models/{$model}:batchEmbedContents")
                    ->withHeader('x-goog-api-key', trim((string) $this->googleKey))
                : $this->requests->createRequest('POST', rtrim($this->baseUrl, '/') . '/v1/embeddings')
                    ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey));
            $body = $google
                ? ['requests' => array_map(static fn(string $text): array => [
                    'model' => "models/{$model}",
                    'content' => ['parts' => [['text' => $question ? "task: search result | query: {$text}" : "title: none | text: {$text}"]]],
                    'outputDimensionality' => self::DIMENSIONS,
                ], $batch)]
                : ['model' => $model, 'input' => $batch, 'dimensions' => self::DIMENSIONS];
            $response = $this->http->withHttpsOnly()->withMaxDuration(60)->sendRequest(
                $request->withHeader('Content-Type', 'application/json')->withBody($this->streams->createStream((string) json_encode($body))),
            );
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException("{$model} answered {$response->getStatusCode()} to the embeddings.");
            }
            try {
                $answer = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $unreadable) {
                throw new RuntimeException("{$model} answered the embeddings with no JSON.", previous: $unreadable);
            }
            // Crédit unifié: the tokens it read.
            $read = $google ? $answer['usageMetadata']['promptTokenCount'] ?? null : $answer['usage']['prompt_tokens'] ?? null;
            $this->meter?->charge('files', [($google ? 'google/' : 'openai/') . "{$model}:input" => $read], $model);
            $data = $answer[$google ? 'embeddings' : 'data'] ?? null;
            if (!is_array($data) || count($data) !== count($batch)) {
                throw new RuntimeException("{$model} did not answer one vector per text.");
            }
            if (!$google) {
                usort($data, static fn(array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
            }
            foreach ($data as $one) {
                $vector = $one[$google ? 'values' : 'embedding'] ?? null;
                if (!is_array($vector) || count($vector) !== self::DIMENSIONS) {
                    throw new RuntimeException("{$model} answered a vector of another size.");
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

<?php

declare(strict_types=1);

namespace Assistant\Infrastructure;

use JsonException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

/**
 * The search index of the assistant (lot 7): Qdrant, on the private network of the platform. One collection, two
 * vectors per fragment, its meaning and its words; each point names its company and its course and nothing else (no
 * text leaves MySQL). Every search is filtered by company and by the courses the person may read.
 */
final class Qdrant
{
    private string $url;
    private string $apiKey;
    private string $collection;

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        ?string $url = null,
        ?string $apiKey = null,
        ?string $collection = null,
    ) {
        $this->url = rtrim($url ?? (string) env('QDRANT_URL', 'http://qdrant:6333'), '/');
        $this->apiKey = $apiKey ?? (string) env('QDRANT__SERVICE__API_KEY', '');
        $this->collection = $collection ?? (string) env('QDRANT_COLLECTION', 'knowledge');
    }

    /** The collection, made the first time with its two vectors and the keys it filters on. */
    public function ensure(): void
    {
        if ($this->call('GET', "/collections/{$this->collection}/exists")['exists'] ?? false) {
            return;
        }
        $this->call('PUT', "/collections/{$this->collection}", [
            'vectors' => ['meaning' => ['size' => Embeddings::DIMENSIONS, 'distance' => 'Cosine']],
            'sparse_vectors' => ['words' => ['modifier' => 'idf']],
        ]);
        // The company is the tenant: its points are stored together, and every search names it.
        $this->call('PUT', "/collections/{$this->collection}/index?wait=true", ['field_name' => 'workspace', 'field_schema' => ['type' => 'keyword', 'is_tenant' => true]]);
        $this->call('PUT', "/collections/{$this->collection}/index?wait=true", ['field_name' => 'course', 'field_schema' => 'keyword']);
    }

    /** Every point gone, the collection made again: the fragments are pushed back from MySQL. */
    public function recreate(): void
    {
        $this->call('DELETE', "/collections/{$this->collection}");
        $this->ensure();
    }

    /**
     * @param list<array{id: string, workspace: string, course: string, meaning: list<float>|null, words: array{indices: list<int>, values: list<float>}}> $points
     */
    public function upsert(array $points): void
    {
        if ($points === []) {
            return;
        }
        $this->call('PUT', "/collections/{$this->collection}/points?wait=true", ['points' => array_map(static function (array $p): array {
            $vector = [];
            if ($p['meaning'] !== null) {
                $vector['meaning'] = $p['meaning'];
            }
            if ($p['words']['indices'] !== []) {
                $vector['words'] = $p['words'];
            }

            return ['id' => $p['id'], 'vector' => (object) $vector, 'payload' => ['workspace' => $p['workspace'], 'course' => $p['course']]];
        }, $points)]);
    }

    /** @param list<string> $ids */
    public function delete(array $ids): void
    {
        if ($ids !== []) {
            $this->call('POST', "/collections/{$this->collection}/points/delete?wait=true", ['points' => $ids]);
        }
    }

    /** Every point of a course: it is no longer published, or no longer exists. */
    public function forgetCourse(string $course): void
    {
        $this->call('POST', "/collections/{$this->collection}/points/delete?wait=true", ['filter' => ['must' => [['key' => 'course', 'match' => ['value' => $course]]]]]);
    }

    /** Every point of a company: it was deleted. */
    public function forgetWorkspace(string $workspace): void
    {
        $this->ensure();
        $this->call('POST', "/collections/{$this->collection}/points/delete?wait=true", ['filter' => ['must' => [['key' => 'workspace', 'match' => ['value' => $workspace]]]]]);
    }

    /**
     * The fragments closest to a question, by meaning and by words fused (reciprocal rank), within one company and
     * the courses given; a search by words alone when the meaning is unknown.
     *
     * @param list<string> $courses
     * @param list<float>|null $meaning
     * @param array{indices: list<int>, values: list<float>} $words
     * @return list<array{id: string, score: float}>
     */
    public function search(string $workspace, array $courses, ?array $meaning, array $words, int $limit): array
    {
        $filter = ['must' => [
            ['key' => 'workspace', 'match' => ['value' => $workspace]],
            ['key' => 'course', 'match' => ['any' => $courses]],
        ]];
        $ways = [];
        if ($meaning !== null) {
            $ways[] = ['query' => $meaning, 'using' => 'meaning', 'filter' => $filter, 'limit' => $limit * 3];
        }
        if ($words['indices'] !== []) {
            $ways[] = ['query' => $words, 'using' => 'words', 'filter' => $filter, 'limit' => $limit * 3];
        }
        if ($ways === []) {
            return [];
        }
        $body = count($ways) === 1
            ? $ways[0] + ['with_payload' => false]
            : ['prefetch' => $ways, 'query' => ['fusion' => 'rrf'], 'filter' => $filter, 'limit' => $limit, 'with_payload' => false];
        $body['limit'] = $limit;
        $points = $this->call('POST', "/collections/{$this->collection}/points/query", $body)['points'] ?? [];

        return array_map(static fn(array $p): array => ['id' => (string) $p['id'], 'score' => (float) ($p['score'] ?? 0)], $points);
    }

    /** How many points the collection holds, or null when the index cannot be reached. */
    public function count(): ?int
    {
        try {
            $this->ensure();

            return (int) ($this->call('POST', "/collections/{$this->collection}/points/count", ['exact' => true])['count'] ?? 0);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed> the « result » of the answer
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        $request = $this->requests->createRequest($method, $this->url . $path)->withHeader('Accept', 'application/json');
        if ($this->apiKey !== '') {
            $request = $request->withHeader('api-key', $this->apiKey);
        }
        if ($body !== null) {
            $request = $request->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream((string) json_encode($body, JSON_PRESERVE_ZERO_FRACTION)));
        }
        try {
            $response = $this->http->sendRequest($request);
        } catch (\Throwable $unreachable) {
            throw new RuntimeException('The search index cannot be reached.', previous: $unreachable);
        }
        $status = $response->getStatusCode();
        // A collection already gone is what a deletion wanted.
        if ($method === 'DELETE' && $status === 404) {
            return [];
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("The search index answered $status to $method " . strtok($path, '?') . '.');
        }
        try {
            $answer = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $unreadable) {
            throw new RuntimeException('The search index answered with no JSON.', previous: $unreadable);
        }

        return is_array($answer['result'] ?? null) ? $answer['result'] : [];
    }
}

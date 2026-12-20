<?php

declare(strict_types=1);

namespace Assistant\Infrastructure;

use JsonException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Throwable;

/**
 * Dedicated Qdrant vector index for the Enterprise Knowledge Base (`workspace_knowledge`).
 * Kept completely isolated from the Learner Assistant's `knowledge` collection so internal
 * company documents, brand guidelines, URL crawls, and asset descriptions power AI creation
 * without leaking into learner course search.
 */
final class WorkspaceQdrant
{
    private string $url;
    private string $apiKey;
    private string $collection;
    private bool $ensured = false;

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
        $this->collection = $collection ?? (string) env('QDRANT_KB_COLLECTION', 'workspace_knowledge');
    }

    public function ensure(): void
    {
        if ($this->ensured) {
            return;
        }
        if ($this->call('GET', "/collections/{$this->collection}/exists")['exists'] ?? false) {
            $this->ensured = true;

            return;
        }
        $this->call('PUT', "/collections/{$this->collection}", [
            'vectors' => ['meaning' => ['size' => Embeddings::DIMENSIONS, 'distance' => 'Cosine']],
            'sparse_vectors' => ['words' => ['modifier' => 'idf']],
        ]);
        $this->call('PUT', "/collections/{$this->collection}/index?wait=true", [
            'field_name' => 'workspace',
            'field_schema' => ['type' => 'keyword', 'is_tenant' => true],
        ]);
        $this->call('PUT', "/collections/{$this->collection}/index?wait=true", [
            'field_name' => 'item',
            'field_schema' => 'keyword',
        ]);
        $this->call('PUT', "/collections/{$this->collection}/index?wait=true", [
            'field_name' => 'kind',
            'field_schema' => 'keyword',
        ]);
        $this->ensured = true;
    }

    public function isReachable(): bool
    {
        try {
            $this->ensure();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Drops and recreates the `workspace_knowledge` collection (used during disaster recovery rebuild). */
    public function recreate(): void
    {
        try {
            $this->call('DELETE', "/collections/{$this->collection}");
        } catch (Throwable) {
            // Collection may not exist yet on a fresh Qdrant volume.
        }
        $this->ensured = false;
        $this->ensure();
    }

    /**
     * @param list<array{id: string, workspace: string, item: string, kind: string, meaning: list<float>|null, words: array{indices: list<int>, values: list<float>}}> $points
     */
    public function upsert(array $points): void
    {
        if ($points === []) {
            return;
        }
        $this->ensure();
        $this->call('PUT', "/collections/{$this->collection}/points?wait=true", [
            'points' => array_map(static function (array $p): array {
                $vector = [];
                if ($p['meaning'] !== null) {
                    $vector['meaning'] = $p['meaning'];
                }
                if ($p['words']['indices'] !== []) {
                    $vector['words'] = $p['words'];
                }

                return [
                    'id' => $p['id'],
                    'vector' => (object) $vector,
                    'payload' => [
                        'workspace' => $p['workspace'],
                        'item' => $p['item'],
                        'kind' => $p['kind'],
                    ],
                ];
            }, $points),
        ]);
    }

    /** Removes every vector point belonging to a Knowledge Base item. */
    public function forgetItem(string $workspace, string $itemId): void
    {
        try {
            $this->ensure();
            $this->call('POST', "/collections/{$this->collection}/points/delete?wait=true", [
                'filter' => [
                    'must' => [
                        ['key' => 'workspace', 'match' => ['value' => $workspace]],
                        ['key' => 'item', 'match' => ['value' => $itemId]],
                    ],
                ],
            ]);
        } catch (Throwable) {
            // Best-effort cleanup when Qdrant is offline; sync reconciles later.
        }
    }

    /** Every point of a company: it was deleted. Unlike forgetItem, a failure is thrown, for the caller to log. */
    public function forgetWorkspace(string $workspace): void
    {
        $this->ensure();
        $this->call('POST', "/collections/{$this->collection}/points/delete?wait=true", [
            'filter' => ['must' => [['key' => 'workspace', 'match' => ['value' => $workspace]]]],
        ]);
    }

    /**
     * Hybrid search (dense meaning + sparse words RRF fusion) scoped strictly to one workspace.
     *
     * @param list<string>|null $kinds
     * @param list<float>|null $meaning
     * @param array{indices: list<int>, values: list<float>} $words
     * @param list<string>|null $itemIds
     * @return list<array{id: string, score: float}>
     */
    public function search(string $workspace, ?array $kinds, ?array $meaning, array $words, int $limit, ?array $itemIds = null): array
    {
        $this->ensure();
        $must = [
            ['key' => 'workspace', 'match' => ['value' => $workspace]],
        ];
        if ($kinds !== null && $kinds !== []) {
            $must[] = ['key' => 'kind', 'match' => ['any' => array_values($kinds)]];
        }
        if ($itemIds !== null && $itemIds !== []) {
            $must[] = ['key' => 'item', 'match' => ['any' => array_values($itemIds)]];
        }
        $filter = ['must' => $must];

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

        return array_map(
            static fn(array $p): array => ['id' => (string) $p['id'], 'score' => (float) ($p['score'] ?? 0)],
            $points,
        );
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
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
        } catch (Throwable $unreachable) {
            throw new RuntimeException('The knowledge vector index cannot be reached.', previous: $unreachable);
        }
        $status = $response->getStatusCode();
        if ($method === 'DELETE' && $status === 404) {
            return [];
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("The knowledge vector index answered {$status} to {$method} " . strtok($path, '?') . '.');
        }
        try {
            $answer = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $unreadable) {
            throw new RuntimeException('The knowledge vector index answered with invalid JSON.', previous: $unreadable);
        }

        return is_array($answer['result'] ?? null) ? $answer['result'] : [];
    }
}

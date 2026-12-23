<?php

declare(strict_types=1);

namespace Ai\Infrastructure;

use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;

/**
 * The whole catalog of OpenRouter, every type of model, kept in a file and
 * read again once a day: the administrator searches it and adds what the
 * plans will offer. Which models have a zero-retention endpoint is read from
 * the same catalog, filtered by OpenRouter.
 *
 * Avatawork shipped a list written by hand; this one is OpenRouter's own.
 */
class OpenRouterCatalog
{
    private const URL = 'https://openrouter.ai/api/v1/models?output_modalities=all';
    private const MAX_AGE = 86_400;
    private const MAX_BYTES = 30 * 1024 * 1024;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
        #[Inject('option.openrouter.api_key')]
        private ?string $apiKey = null,
    ) {
    }

    /** @return array{models:list<array<string,mixed>>, fetched_at:?int} */
    public function all(bool $refresh = false): array
    {
        $file = $this->file();
        $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $fresh = is_array($cached) && ($cached['fetched_at'] ?? 0) > time() - self::MAX_AGE;
        if (!$refresh && $fresh) {
            return $cached;
        }
        try {
            $all = $this->fetch(self::URL);
            $zdr = array_flip(array_column($this->fetch(self::URL . '&zdr=true'), 'id'));
            $models = array_map(fn(array $m): array => self::facts($m, isset($zdr[$m['id'] ?? ''])), $all);
            $catalog = ['models' => $models, 'fetched_at' => time()];
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

            return $catalog;
        } catch (Throwable $e) {
            // Yesterday's catalog is better than none; none is said plainly.
            if (is_array($cached)) {
                return $cached;
            }
            throw new RuntimeException('Le catalogue d\'OpenRouter est injoignable : ' . $e->getMessage());
        }
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        foreach ($this->all()['models'] as $model) {
            if ($model['id'] === $id) {
                return $model;
            }
        }

        return null;
    }

    /**
     * @return array{items:list<array<string,mixed>>, total:int}
     */
    public function search(string $query = '', string $type = '', int $offset = 0, int $limit = 50): array
    {
        $words = array_filter(explode(' ', mb_strtolower(trim($query))));
        $found = array_values(array_filter($this->all()['models'], static function (array $m) use ($words, $type): bool {
            if ($type !== '' && $m['type'] !== $type) {
                return false;
            }
            $hay = mb_strtolower($m['id'] . ' ' . $m['name'] . ' ' . ($m['provider'] ?? ''));
            foreach ($words as $word) {
                if (!str_contains($hay, $word)) {
                    return false;
                }
            }

            return true;
        }));

        return ['items' => array_slice($found, max(0, $offset), max(1, min(200, $limit))), 'total' => count($found)];
    }

    /**
     * What the platform keeps of a model of the catalog.
     *
     * @param array<string,mixed> $m
     * @return array<string,mixed>
     */
    public static function facts(array $m, bool $zdr): array
    {
        $out = (array) ($m['architecture']['output_modalities'] ?? []);
        $type = match (true) {
            in_array('text', $out, true) => 'llm',
            in_array('image', $out, true) => 'image',
            in_array('embeddings', $out, true) => 'embedding',
            in_array('speech', $out, true), in_array('audio', $out, true) => 'speech',
            in_array('transcription', $out, true) => 'transcription',
            in_array('video', $out, true) => 'video',
            in_array('rerank', $out, true) => 'rerank',
            default => 'other',
        };
        $params = (array) ($m['supported_parameters'] ?? []);
        $endpoints = (array) ($m['endpoints'] ?? []);

        return [
            'id' => (string) ($m['id'] ?? ''),
            'name' => (string) ($m['name'] ?? $m['id'] ?? ''),
            'provider' => explode('/', (string) ($m['id'] ?? ''))[0],
            'description' => mb_substr((string) ($m['description'] ?? ''), 0, 600),
            'type' => $type,
            'input' => array_values((array) ($m['architecture']['input_modalities'] ?? [])),
            'output' => array_values($out),
            'context' => (int) ($m['context_length'] ?? 0),
            'prices' => [
                'prompt' => (string) ($m['pricing']['prompt'] ?? '0'),
                'completion' => (string) ($m['pricing']['completion'] ?? '0'),
                'image' => (string) ($m['pricing']['image'] ?? '0'),
                'request' => (string) ($m['pricing']['request'] ?? '0'),
                'cache_read' => $m['pricing']['input_cache_read'] ?? null,
                'cache_write' => $m['pricing']['input_cache_write'] ?? null,
            ],
            'tools' => in_array('tools', $params, true),
            'messages_api' => in_array('/api/v1/messages', $endpoints, true),
            'reasoning' => is_array($m['reasoning'] ?? null) ? $m['reasoning'] : null,
            'zdr' => $zdr,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function fetch(string $url): array
    {
        $request = $this->requests->createRequest('GET', $url)->withHeader('Accept', 'application/json');
        if (trim((string) $this->apiKey) !== '') {
            $request = $request->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey));
        }
        $response = $this->http->withHttpsOnly()->withMaxBytes(self::MAX_BYTES)->withMaxDuration(60)->sendRequest($request);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('HTTP ' . $response->getStatusCode());
        }
        $data = json_decode((string) $response->getBody(), true)['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('réponse illisible');
        }

        return array_values(array_filter($data, 'is_array'));
    }

    private function file(): string
    {
        return rtrim($this->cacheDir, '/') . '/openrouter/catalog.json';
    }
}

<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Easy\Container\Attributes\Inject;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

/**
 * Sends a Messages request with the key of the platform. The screenshots pass
 * through memory: nothing here logs, stores or keeps them.
 *
 * Every answer is paid in credits by the workspace of the request, from its
 * `usage` (crédit unifié, PR 3); a workspace with nothing left is refused
 * before the call.
 *
 * ponytail: one PHP worker waits for each call, no streaming. A dedicated pool
 * or a queue when many workstations run at once.
 */
class ClaudeRelay
{
    private const API_VERSION = '2026-10-21';
    public const FILES_BETA = 'files-api-2025-04-14';
    private const MAX_ANSWER_BYTES = 10 * 1024 * 1024;
    private const MAX_FILE_BYTES = 100 * 1024 * 1024;
    /** Under STALE_SECONDS (1080 s) so complex Opus 5.5 compositions stream cleanly to completion. */
    private const MAX_SECONDS = 900.0;
    private const IDLE_SECONDS = 180.0;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.anthropic.api_key')]
        private ?string $apiKey = null,
        private string $baseUrl = 'https://api.anthropic.com',
        #[Inject('option.openrouter.api_key')]
        private ?string $openRouterKey = null,
        private string $openRouterUrl = 'https://openrouter.ai/api',
        private ?CreditMeter $meter = null,
    ) {
    }

    public function isConfigured(bool $openRouter = false): bool
    {
        return trim((string) ($openRouter ? $this->openRouterKey : $this->apiKey)) !== '';
    }

    /**
     * @param list<string> $betas
     * @throws ClientExceptionInterface
     */
    public function send(string $body, array $betas = [], bool $openRouter = false): ResponseInterface
    {
        $this->meter?->assertCanSpend();
        $response = $this->client($openRouter)->sendRequest($this->request($body, $openRouter, $betas));
        $model = $this->meter === null ? null : self::model($body);
        if ($model !== null && $response->getStatusCode() === 200) {
            $answer = $response->getBody();
            $usage = json_decode((string) $answer, true)['usage'] ?? null;
            if ($answer->isSeekable()) {
                $answer->rewind();
            }
            if (is_array($usage)) {
                $this->meter?->chargeTokens($openRouter, $model, $usage);
            }
        }

        return $response;
    }

    /**
     * The same call, read as it comes: the conversation of the creator shows
     * the answer while Claude writes it. The body asks for `stream: true`.
     *
     * @param list<string> $betas
     */
    public function stream(string $body, bool $openRouter = false, array $betas = []): StreamedResponse
    {
        $this->meter?->assertCanSpend();
        $response = $this->client($openRouter)->sendStreaming($this->request($body, $openRouter, $betas));
        $model = $this->meter === null ? null : self::model($body);
        if ($model === null || $response->getStatusCode() !== 200) {
            return $response;
        }
        $meter = $this->meter;
        $usage = [];
        $line = '';
        $read = static function (string $text) use (&$usage): void {
            if (!str_starts_with($text, 'data:') || !str_contains($text, '"usage"')) {
                return;
            }
            $event = json_decode(trim(substr($text, 5)), true);
            $seen = $event['message']['usage'] ?? $event['usage'] ?? null;
            foreach (is_array($seen) ? $seen : [] as $field => $count) {
                // message_start gives the input, message_delta the output so far: each count only grows.
                if (is_numeric($count)) {
                    $usage[$field] = max((float) ($usage[$field] ?? 0), (float) $count);
                }
            }
        };

        return $response->observe(
            static function (string $chunk) use (&$line, $read): void {
                $parts = explode("\n", $line . $chunk);
                $line = array_pop($parts);
                array_map($read, array_map('rtrim', $parts));
            },
            static function () use (&$line, &$usage, $read, $meter, $openRouter, $model): void {
                $read(rtrim($line));
                if ($usage !== []) {
                    $meter->chargeTokens($openRouter, $model, $usage);
                }
            },
        );
    }

    /** The model a request body asks for; what its tokens are priced at. */
    private static function model(string $body): ?string
    {
        $model = json_decode($body, true)['model'] ?? null;

        return is_string($model) && $model !== '' ? $model : null;
    }

    /**
     * Every model this key can call, newest first: Anthropic's own list, free of charge.
     *
     * @return non-empty-list<array<string,mixed>>
     * @throws ClientExceptionInterface
     */
    public function models(): array
    {
        $req = $this->requests->createRequest('GET', $this->baseUrl . '/v1/models?limit=1000')
            ->withHeader('x-api-key', trim((string) $this->apiKey))
            ->withHeader('anthropic-version', self::API_VERSION);
        $res = $this->client()->withMaxDuration(30.0)->sendRequest($req);
        $data = $res->getStatusCode() === 200 ? json_decode((string) $res->getBody(), true)['data'] ?? null : null;
        $models = is_array($data) ? array_values(array_filter($data, static fn(mixed $m): bool => is_array($m) && is_string($m['id'] ?? null))) : [];
        if ($models === []) {
            throw new \RuntimeException('Anthropic did not give its models (HTTP ' . $res->getStatusCode() . ').');
        }

        return $models;
    }

    /**
     * Retrieves metadata (`filename`, `mime_type`, `size_bytes`) for a file produced by Anthropic `code_execution`.
     *
     * @return array<string,mixed>
     * @throws ClientExceptionInterface
     */
    public function fileMetadata(string $fileId): array
    {
        $id = self::validFileId($fileId);
        $req = $this->requests->createRequest('GET', $this->baseUrl . '/v1/files/' . $id)
            ->withHeader('x-api-key', trim((string) $this->apiKey))
            ->withHeader('anthropic-version', self::API_VERSION)
            ->withHeader('anthropic-beta', self::FILES_BETA);
        $res = $this->client()->sendRequest($req);
        if ($res->getStatusCode() !== 200) {
            return [];
        }
        $decoded = json_decode((string) $res->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Downloads raw bytes of a file produced by Anthropic `code_execution` (Files API).
     *
     * @throws ClientExceptionInterface
     */
    public function downloadFile(string $fileId): ResponseInterface
    {
        $id = self::validFileId($fileId);
        $req = $this->requests->createRequest('GET', $this->baseUrl . '/v1/files/' . $id . '/content')
            ->withHeader('x-api-key', trim((string) $this->apiKey))
            ->withHeader('anthropic-version', self::API_VERSION)
            ->withHeader('anthropic-beta', self::FILES_BETA);
        $http = str_starts_with($this->baseUrl, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes(self::MAX_FILE_BYTES)
            ->withMaxDuration(120.0)
            ->withIdleTimeout(60.0)
            ->sendRequest($req);
    }

    private static function validFileId(string $fileId): string
    {
        $clean = trim($fileId);
        if (preg_match('/\Afile_[A-Za-z0-9_-]{8,96}\z/', $clean) !== 1) {
            throw new \InvalidArgumentException('Identifiant de fichier Anthropic invalide.');
        }

        return $clean;
    }

    private function client(bool $openRouter = false): GuardedClientInterface
    {
        $url = $openRouter ? $this->openRouterUrl : $this->baseUrl;
        $http = str_starts_with($url, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes(self::MAX_ANSWER_BYTES)
            ->withMaxDuration(self::MAX_SECONDS)
            ->withIdleTimeout(self::IDLE_SECONDS);
    }

    /** @param list<string> $betas */
    private function request(string $body, bool $openRouter = false, array $betas = []): RequestInterface
    {
        if ($openRouter) {
            return $this->requests->createRequest('POST', $this->openRouterUrl . '/v1/messages')
                ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey))
                ->withHeader('anthropic-version', self::API_VERSION)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream($body));
        }

        $req = $this->requests->createRequest('POST', $this->baseUrl . '/v1/messages')
            ->withHeader('x-api-key', trim((string) $this->apiKey))
            ->withHeader('anthropic-version', self::API_VERSION)
            ->withHeader('Content-Type', 'application/json');
        if ($betas !== []) {
            $req = $req->withHeader('anthropic-beta', implode(',', $betas));
        }

        return $req->withBody($this->streams->createStream($body));
    }
}

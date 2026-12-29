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
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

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
    /** Who can be asked, by the `provider` of a model, and the name the administrator reads. */
    public const PROVIDERS = ['anthropic' => 'Claude', 'openrouter' => 'OpenRouter', 'openai' => 'OpenAI'];

    private const API_VERSION = '2026-10-21';
    private const MAX_ANSWER_BYTES = 10 * 1024 * 1024;
    private const MAX_FILE_BYTES = 100 * 1024 * 1024;
    /** The longest answer, its commands included, streams to its end: cut before, it would be paid and asked again. A silent one is cut much sooner. */
    private const MAX_SECONDS = 3600.0;
    private const IDLE_SECONDS = 180.0;
    /** An answer that has started gives a sign of life every 30 seconds, even while a long command runs (measured 24/12/2026): two missed, it is cut. */
    private const QUIET_SECONDS = 75.0;
    /** OpenAI says nothing while it thinks at its deepest levels. */
    private const THINKING_SECONDS = 600.0;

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
        #[Inject('option.openai.api_key')]
        private ?string $openAiKey = null,
        private string $openAiUrl = 'https://api.openai.com',
    ) {
    }

    public function isConfigured(string $provider = 'anthropic'): bool
    {
        return $this->key($provider) !== '';
    }

    private function key(string $provider): string
    {
        return trim((string) match ($provider) {
            'openrouter' => $this->openRouterKey,
            'openai' => $this->openAiKey,
            default => $this->apiKey,
        });
    }

    /**
     * @param list<string> $betas
     * @throws ClientExceptionInterface
     */
    public function send(string $body, array $betas = [], string $provider = 'anthropic'): ResponseInterface
    {
        $this->meter?->assertCanSpend();
        $response = $this->client($provider)->sendRequest($this->request($body, $provider, $betas));
        if ($provider === 'openai' && $response->getStatusCode() === 200) {
            $response = $response->withoutHeader('Content-Length')->withBody($this->streams->createStream(OpenAiMessages::answer((string) $response->getBody())));
        }
        $model = $this->meter === null ? null : self::model($body);
        if ($model !== null && $response->getStatusCode() === 200) {
            $answer = $response->getBody();
            $usage = json_decode((string) $answer, true)['usage'] ?? null;
            if ($answer->isSeekable()) {
                $answer->rewind();
            }
            if (is_array($usage)) {
                $this->meter?->chargeTokens($provider, $model, $usage);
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
    public function stream(string $body, string $provider = 'anthropic', array $betas = []): StreamedResponse
    {
        $this->meter?->assertCanSpend();
        $response = $this->client($provider)->sendStreaming($this->request($body, $provider, $betas));
        if ($provider === 'anthropic') {
            $response->quietAtMost(self::QUIET_SECONDS);
        } elseif ($provider === 'openai' && $response->getStatusCode() === 200) {
            $response->through((new OpenAiMessages())->read(...));
        }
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
                } elseif (is_array($count) && $count !== []) {
                    $usage[$field] = $count;
                }
            }
        };

        return $response->observe(
            static function (string $chunk) use (&$line, $read): void {
                $parts = explode("\n", $line . $chunk);
                $line = array_pop($parts);
                array_map($read, array_map('rtrim', $parts));
            },
            static function () use (&$line, &$usage, $read, $meter, $provider, $model): void {
                $read(rtrim($line));
                if ($usage !== []) {
                    $meter->chargeTokens($provider, $model, $usage);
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
     * Every model this key can call, from the own list of Anthropic (newest first) or OpenAI, free of charge.
     *
     * @return non-empty-list<array<string,mixed>>
     * @throws ClientExceptionInterface
     */
    public function models(string $provider = 'anthropic'): array
    {
        $req = $provider === 'openai'
            ? $this->requests->createRequest('GET', $this->openAiUrl . '/v1/models')->withHeader('Authorization', 'Bearer ' . $this->key($provider))
            : $this->requests->createRequest('GET', $this->baseUrl . '/v1/models?limit=1000')
                ->withHeader('x-api-key', $this->key($provider))
                ->withHeader('anthropic-version', self::API_VERSION);
        $res = $this->client($provider)->withMaxDuration(30.0)->sendRequest($req);
        $data = $res->getStatusCode() === 200 ? json_decode((string) $res->getBody(), true)['data'] ?? null : null;
        $models = is_array($data) ? array_values(array_filter($data, static fn(mixed $m): bool => is_array($m) && is_string($m['id'] ?? null))) : [];
        if ($models === []) {
            throw new \RuntimeException($provider . ' did not give its models (HTTP ' . $res->getStatusCode() . ').');
        }

        return $models;
    }

    /**
     * Gives the provider a file for its sandbox and its models, under an id of its own, for `$seconds` (an hour to ninety
     * days).
     *
     * @throws ClientExceptionInterface
     */
    public function uploadFile(string $name, string $mediaType, string $contents, int $seconds): string
    {
        $form = new FormDataPart([
            'file' => new DataPart($contents, self::fileName($name), $mediaType),
            'expires_in_seconds' => (string) $seconds,
        ]);
        $request = $this->file('POST', '')
            ->withHeader('Content-Type', $form->getPreparedHeaders()->get('Content-Type')?->getBodyAsString() ?? '')
            ->withBody($this->streams->createStream($form->bodyToString()));
        $response = $this->files()->sendRequest($request);
        $id = json_decode((string) $response->getBody(), true)['id'] ?? null;
        if ($response->getStatusCode() !== 200 || !is_string($id)) {
            throw new RuntimeException('The provider answered ' . $response->getStatusCode() . ' to a file.');
        }

        return self::validFileId($id);
    }

    /** The name of a file in the sandbox, without what the provider refuses in one. */
    public static function fileName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('~[\s<>:"|?*\\\\/\x00-\x1F]+~u', ' ', $name)) ?: 'fichier', -200);
    }

    /**
     * What the provider says of a file made in its sandbox: `filename`, `mime_type`, `size_bytes`.
     *
     * @return array<string,mixed>
     * @throws ClientExceptionInterface
     */
    public function fileMetadata(string $fileId): array
    {
        $response = $this->files()->sendRequest($this->file('GET', '/' . self::validFileId($fileId)));
        $said = $response->getStatusCode() === 200 ? json_decode((string) $response->getBody(), true) : null;

        return is_array($said) ? $said : [];
    }

    /**
     * The bytes of a file made in the sandbox. Those of a file we gave are never given back.
     *
     * @throws ClientExceptionInterface
     */
    public function downloadFile(string $fileId): ResponseInterface
    {
        return $this->files()->sendRequest($this->file('GET', '/' . self::validFileId($fileId) . '/content'));
    }

    /** @throws ClientExceptionInterface */
    public function deleteFile(string $fileId): void
    {
        $this->files()->sendRequest($this->file('DELETE', '/' . self::validFileId($fileId)));
    }

    private function file(string $method, string $path): RequestInterface
    {
        return $this->requests->createRequest($method, $this->baseUrl . '/v1/files' . $path)
            ->withHeader('x-api-key', trim((string) $this->apiKey))
            ->withHeader('anthropic-version', self::API_VERSION);
    }

    private function files(): GuardedClientInterface
    {
        return $this->client()->withMaxBytes(self::MAX_FILE_BYTES)->withMaxDuration(120.0)->withIdleTimeout(60.0);
    }

    private static function validFileId(string $fileId): string
    {
        $clean = trim($fileId);
        if (preg_match('/\Afile_[A-Za-z0-9_-]{8,96}\z/', $clean) !== 1) {
            throw new \InvalidArgumentException('Identifiant de fichier Anthropic invalide.');
        }

        return $clean;
    }

    private function client(string $provider = 'anthropic'): GuardedClientInterface
    {
        $url = match ($provider) {
            'openrouter' => $this->openRouterUrl,
            'openai' => $this->openAiUrl,
            default => $this->baseUrl,
        };
        $http = str_starts_with($url, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes(self::MAX_ANSWER_BYTES)
            ->withMaxDuration(self::MAX_SECONDS)
            ->withIdleTimeout($provider === 'openai' ? self::THINKING_SECONDS : self::IDLE_SECONDS);
    }

    /** @param list<string> $betas */
    private function request(string $body, string $provider, array $betas): RequestInterface
    {
        if ($provider === 'openai') {
            return $this->requests->createRequest('POST', $this->openAiUrl . '/v1/responses')
                ->withHeader('Authorization', 'Bearer ' . $this->key($provider))
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream(OpenAiMessages::request($body)));
        }
        if ($provider === 'openrouter') {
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

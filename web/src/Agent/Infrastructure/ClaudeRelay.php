<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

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
 * ponytail: one PHP worker waits for each call, no streaming. A dedicated pool
 * or a queue when many workstations run at once.
 */
class ClaudeRelay
{
    private const API_VERSION = '2026-10-21';
    private const MAX_ANSWER_BYTES = 10 * 1024 * 1024;
    /** Under STALE_SECONDS (540 s) so complex Opus 5.5 Moyen compositions stream cleanly to completion. */
    private const MAX_SECONDS = 480.0;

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
    public function send(string $body, array $betas = []): ResponseInterface
    {
        return $this->client()->sendRequest($this->request($body, false, $betas));
    }

    /**
     * The same call, read as it comes: the conversation of the creator shows
     * the answer while Claude writes it. The body asks for `stream: true`.
     *
     * @param list<string> $betas
     */
    public function stream(string $body, bool $openRouter = false, array $betas = []): StreamedResponse
    {
        return $this->client($openRouter)->sendStreaming($this->request($body, $openRouter, $betas));
    }

    private function client(bool $openRouter = false): GuardedClientInterface
    {
        $url = $openRouter ? $this->openRouterUrl : $this->baseUrl;
        $http = str_starts_with($url, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes(self::MAX_ANSWER_BYTES)
            ->withMaxDuration(self::MAX_SECONDS)
            ->withIdleTimeout(self::MAX_SECONDS);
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

<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** A guarded client that answers in order and keeps what it was sent. */
final class FakeGuardedClient implements GuardedClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];
    public bool $httpsOnly = false;
    public ?int $maxBytes = null;

    /** @param list<ResponseInterface|RuntimeException> $answers */
    public function __construct(public array $answers)
    {
    }

    public function withHttpsOnly(): static
    {
        $this->httpsOnly = true;

        return $this;
    }

    public function withMaxBytes(int $bytes): static
    {
        $this->maxBytes = $bytes;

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
        $this->requests[] = $request;
        $answer = array_shift($this->answers) ?? throw new RuntimeException('No more answers.');
        if ($answer instanceof RuntimeException) {
            throw $answer;
        }

        return $answer;
    }

    /** The next answer, read in pieces of 7 bytes: a line of an event stream arrives cut in two. */
    public function sendStreaming(RequestInterface $request): StreamedResponse
    {
        $answer = $this->sendRequest($request);
        $body = (string) $answer->getBody();
        $http = new MockHttpClient(new MockResponse($body === '' ? [] : str_split($body, 7)));

        return new StreamedResponse($http, $http->request('GET', 'https://fake.test/'), $answer->getStatusCode(), [], 5.0, 10 << 20);
    }
}

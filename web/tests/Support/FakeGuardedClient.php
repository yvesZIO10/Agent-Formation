<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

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

    public function sendStreaming(RequestInterface $request): StreamedResponse
    {
        throw new RuntimeException('Not used.');
    }
}
